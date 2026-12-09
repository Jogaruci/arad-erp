<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Administration -> System (Super Admin only): server check, encrypted backups of the whole system
 * (database + files + APP_KEY), installation package of this version, restore of a backup.
 * The work is done by scripts/system-*.sh, started in the background; their logs sit next to the files.
 */
final class SystemController extends Controller
{
    private const NAME = '/^[A-Za-z0-9._-]+\.(erpbak|tar\.gz|log)$/';

    public const PHP_EXTENSIONS = ['pdo_pgsql', 'pgsql', 'intl', 'mbstring', 'dom', 'simplexml', 'xmlwriter', 'zip', 'gd', 'bcmath', 'curl',
        'redis', 'fileinfo', 'openssl', 'tokenizer', 'ctype', 'zend opcache'];

    public function index(Request $request): Response
    {
        $this->superAdmin($request);

        return Inertia::render('core/System', [
            'checks' => $this->checks(),
            'files' => $this->files(),
            'version' => $this->version(),
            'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
        ]);
    }

    /** List of files and jobs (JSON, polled while something runs). */
    public function status(Request $request): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['files' => $this->files()]);
    }

    public function backup(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $d = $request->validate([
            'password' => ['required', 'string', 'min:10', 'max:200', 'confirmed'],
            'files' => ['boolean'],
        ]);
        $this->noRunningJob();
        $name = 'backup-' . now()->format('Ymd-His') . '-' . $this->slug() . '.erpbak';
        $args = [$this->dir() . '/' . $name];
        if (empty($d['files'])) {
            $args[] = '--no-files';
        }
        $this->launch('system-backup.sh', $args, $name, ['ERP_BACKUP_PASSWORD' => $d['password']]);

        return back()->with('success', 'Backup started. Keep the password – without it the backup cannot be opened.');
    }

    public function package(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $this->noRunningJob();
        $name = 'arad-erp-' . ($this->version()['commit'] ?? 'unknown') . '-' . now()->format('Ymd-His') . '.tar.gz';
        $this->launch('system-package.sh', [$this->dir() . '/' . $name], $name, []);

        return back()->with('success', 'Installation package is being prepared.');
    }

    public function download(Request $request, string $name): BinaryFileResponse
    {
        $this->superAdmin($request);
        $path = $this->path($name);
        abort_unless(is_file($path) && ! $this->running($name), 404);

        return response()->download($path, $name, [
            'Content-Type' => str_ends_with($name, '.log') ? 'text/plain; charset=UTF-8' : 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, string $name): RedirectResponse
    {
        $this->superAdmin($request);
        $path = $this->path($name);
        abort_if($this->running($name), 422, 'The job is still running.');
        @unlink($path);
        @unlink($path . '.log');

        return back()->with('success', "{$name} deleted.");
    }

    /** Upload of a backup in pieces (any size, below the PHP upload limit per piece). */
    public function upload(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $d = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:5000'],
            'total' => ['required', 'integer', 'min:1', 'max:5000'],
            'name' => ['required', 'string', 'max:150'],
            'chunk' => ['required', 'file', 'max:20480'],
        ]);
        $part = $this->dir() . '/upload-' . $d['upload_id'] . '.part';
        if ((int) $d['index'] === 0) {
            @unlink($part);
        } elseif (! is_file($part)) {
            throw ValidationException::withMessages(['chunk' => 'Upload interrupted – start again.']);
        }
        $in = fopen($request->file('chunk')->getRealPath(), 'rb');
        $out = fopen($part, 'ab');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        if ((int) $d['index'] + 1 < (int) $d['total']) {
            return response()->json(['ok' => true]);
        }
        $head = (string) file_get_contents($part, false, null, 0, 8);
        if ($head !== 'Salted__') {
            @unlink($part);
            throw ValidationException::withMessages(['chunk' => 'This is not an ARAD ERP backup (.erpbak).']);
        }
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($d['name'], PATHINFO_FILENAME)) ?: 'uploaded';
        $name = 'uploaded-' . now()->format('Ymd-His') . '-' . substr($base, 0, 60) . '.erpbak';
        rename($part, $this->dir() . '/' . $name);
        @chmod($this->dir() . '/' . $name, 0600);

        return response()->json(['ok' => true, 'name' => $name]);
    }

    public function restore(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $d = $request->validate([
            'name' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]+\.erpbak$/'],
            'password' => ['required', 'string', 'max:200'],
            'admin_password' => ['required', 'string'],
            'confirm' => ['required', 'in:RESTORE'],
            'files' => ['boolean'],
        ], ['confirm.in' => 'Type RESTORE in capital letters.']);
        if (! Hash::check($d['admin_password'], (string) $request->user()->getAuthPassword())) {
            throw ValidationException::withMessages(['admin_password' => 'Your password is not correct.']);
        }
        $path = $this->path($d['name']);
        abort_unless(is_file($path), 404);
        $this->noRunningJob();
        // the password is checked before anything is changed
        $check = new Process(['bash', '-c', 'set -o pipefail; openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -md sha256 -pass env:ERP_BACKUP_PASSWORD -in "$0" | tar -xOf - ./manifest.json', $path],
            base_path(), $this->env(['ERP_BACKUP_PASSWORD' => $d['password']]), null, 300);
        $check->run();
        if (! $check->isSuccessful() || ! str_contains($check->getOutput(), 'arad-erp-backup')) {
            throw ValidationException::withMessages(['password' => 'Wrong backup password or damaged file.']);
        }
        $log = 'restore-' . now()->format('Ymd-His') . '.log';
        $args = [$path, '--yes', '--safety-backup'];
        if (empty($d['files'])) {
            $args[] = '--no-files';
        }
        $this->launch('system-restore.sh', $args, $log, ['ERP_BACKUP_PASSWORD' => $d['password']], true);

        return back()->with('success', 'Restore started. The system is unavailable for a few minutes; afterwards log in again.');
    }

    // ------------------------------------------------------------------ helpers

    private function superAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Only a Super Admin can open this page.');
    }

    private function dir(): string
    {
        $dir = storage_path('app/system-backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }

    private function path(string $name): string
    {
        abort_unless(preg_match(self::NAME, $name) === 1, 404);

        return $this->dir() . '/' . $name;
    }

    private function slug(): string
    {
        return preg_replace('/[^a-z0-9.-]+/', '-', strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST))) ?: 'erp';
    }

    /** @param array<string, string> $extra @return array<string, string> */
    private function env(array $extra): array
    {
        $php = '/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        return $extra + [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => getenv('HOME') ?: dirname(base_path()),
            'APP_DIR' => base_path(),
            'PHP' => is_executable($php) ? $php : '/usr/bin/php',
            'LANG' => 'C.UTF-8',
        ];
    }

    /** Starts scripts/<script> in the background; output goes to <dir>/<name>.log, last line "EXIT <code>". */
    private function launch(string $script, array $args, string $name, array $env, bool $logIsName = false): void
    {
        $log = $this->dir() . '/' . ($logIsName ? $name : $name . '.log');
        $cmd = 'umask 077; setsid nohup bash -c \'bash "$0" "$@"; echo "EXIT $?"\' '
            . escapeshellarg(base_path('scripts/' . $script)) . ' ' . implode(' ', array_map('escapeshellarg', $args))
            . ' > ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
        try {
            $p = Process::fromShellCommandline($cmd, base_path(), $this->env($env), null, 30);
            $p->run();
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['general' => 'Cannot start the job: ' . $e->getMessage()]);
        }
        if (! $p->isSuccessful()) {
            throw ValidationException::withMessages(['general' => 'Cannot start the job: ' . trim($p->getErrorOutput())]);
        }
        usleep(300000);
    }

    private function running(string $name): bool
    {
        $log = str_ends_with($name, '.log') ? $this->dir() . '/' . $name : $this->dir() . '/' . $name . '.log';
        if (! is_file($log)) {
            return false;
        }
        $tail = (string) @file_get_contents($log, false, null, max(0, filesize($log) - 4000));

        return ! preg_match('/^EXIT \d+\s*$/m', $tail) && filemtime($log) > time() - 6 * 3600;
    }

    private function noRunningJob(): void
    {
        foreach ($this->files() as $f) {
            if ($f['running']) {
                throw ValidationException::withMessages(['general' => "Wait until {$f['name']} is finished."]);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function files(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*') ?: [] as $path) {
            $name = basename($path);
            if (str_ends_with($name, '.part')) {
                continue;
            }
            if (str_ends_with($name, '.log') && ! str_starts_with($name, 'restore-')) {
                if (! is_file(substr($path, 0, -4))) {
                    // job still running (or failed): its output file does not exist
                    $out[] = $this->entry(substr($name, 0, -4), substr($path, 0, -4));
                }
                continue;
            }
            $out[] = $this->entry($name, $path);
        }
        usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);

        return $out;
    }

    /** @return array<string, mixed> */
    private function entry(string $name, string $path): array
    {
        $isLog = str_starts_with($name, 'restore-');
        $log = $isLog ? $path : $path . '.log';
        $tail = is_file($log) ? (string) @file_get_contents($log, false, null, max(0, filesize($log) - 3000)) : '';
        $exit = preg_match('/^EXIT (\d+)\s*$/m', $tail, $m) ? (int) $m[1] : null;
        $kind = $isLog ? 'restore' : (str_ends_with($name, '.erpbak') ? (str_starts_with($name, 'uploaded-') ? 'uploaded' : 'backup') : 'package');

        return [
            'name' => $name,
            'kind' => $kind,
            'size' => is_file($path) && ! $isLog ? filesize($path) : null,
            'time' => is_file($path) ? filemtime($path) : (is_file($log) ? filemtime($log) : 0),
            'running' => $this->running($name),
            'failed' => $exit !== null && $exit !== 0,
            'log' => is_file($log) ? trim((string) preg_replace('/^EXIT \d+\s*$/m', '', $tail)) : null,
            'has_log' => is_file($log),
        ];
    }

    /** @return array<string, string|null> */
    private function version(): array
    {
        $git = fn (array $a) => $this->run(array_merge(['git', '-C', base_path()], $a));

        return ['commit' => $git(['rev-parse', '--short', 'HEAD']) ?: null, 'title' => $git(['log', '-1', '--format=%s']) ?: null, 'date' => $git(['log', '-1', '--format=%cI']) ?: null];
    }

    private function run(array $cmd): string
    {
        try {
            $p = new Process($cmd, base_path(), $this->env([]), null, 15);
            $p->run();

            return $p->isSuccessful() ? trim($p->getOutput() . ($p->getOutput() === '' ? $p->getErrorOutput() : '')) : '';
        } catch (Throwable) {
            return '';
        }
    }

    /** @return list<array{group: string, label: string, ok: bool|null, value: string}> */
    private function checks(): array
    {
        $c = [];
        $add = function (string $group, string $label, ?bool $ok, string $value) use (&$c): void {
            $c[] = compact('group', 'label', 'ok', 'value');
        };

        $add('PHP', 'PHP version', version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION);
        $mods = array_map('strtolower', get_loaded_extensions());
        $missing = array_values(array_filter(self::PHP_EXTENSIONS, fn ($m) => ! in_array($m, $mods, true)));
        $add('PHP', 'Extensions', $missing === [], $missing === [] ? 'all ' . count(self::PHP_EXTENSIONS) . ' present' : 'missing: ' . implode(', ', $missing));
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $add('PHP', 'proc_open (backups, restore)', ! in_array('proc_open', $disabled, true) && function_exists('proc_open'), in_array('proc_open', $disabled, true) ? 'disabled in php.ini' : 'allowed');
        $add('PHP', 'Upload limit', null, ini_get('upload_max_filesize') . ' / post ' . ini_get('post_max_size'));
        $add('PHP', 'Memory limit', null, (string) ini_get('memory_limit'));

        $server = '';
        try {
            $server = (string) DB::selectOne('SHOW server_version')->server_version;
            $add('Database', 'PostgreSQL server', true, $server);
        } catch (Throwable $e) {
            $add('Database', 'PostgreSQL server', false, $e->getMessage());
        }
        $serverMajor = (int) $server;
        foreach (['pg_dump', 'pg_restore', 'psql'] as $tool) {
            $v = $this->run([$tool, '--version']);
            $major = preg_match('/\) (\d+)/', $v, $m) ? (int) $m[1] : 0;
            $add('Database', $tool, $v !== '' && $major >= $serverMajor, $v !== '' ? $v . ($major < $serverMajor ? " – older than the server ({$serverMajor})" : '') : 'not found');
        }
        $add('Database', 'Size', null, (string) (DB::selectOne('SELECT pg_size_pretty(pg_database_size(current_database())) AS s')->s ?? '?'));

        foreach (['openssl' => ['openssl', 'version'], 'tar' => ['tar', '--version'], 'git' => ['git', '--version'], 'composer' => ['composer', '--version', '--no-ansi'],
            'node' => ['node', '--version'], 'npm' => ['npm', '--version']] as $label => $cmd) {
            $v = strtok($this->run($cmd), "\n") ?: '';
            $add('Programs', $label, $v !== '', $v ?: 'not found');
        }

        $free = @disk_free_space(storage_path());
        $add('Server', 'Free disk space', $free === false ? null : $free > 2 * 1024 ** 3, $free === false ? '?' : round($free / 1024 ** 3, 1) . ' GB');
        $add('Server', 'storage writable', is_writable(storage_path('app')) && is_writable(storage_path('logs')), storage_path());
        try {
            // Redis keeps numbers as text – compare a text value
            $probe = 'ok-' . bin2hex(random_bytes(4));
            Cache::put('erp.system.check', $probe, 10);
            $works = Cache::get('erp.system.check') === $probe;
            $add('Server', 'Cache (' . config('cache.default') . ')', $works, $works ? 'works' : 'value not read back');
        } catch (Throwable $e) {
            $add('Server', 'Cache (' . config('cache.default') . ')', false, $e->getMessage());
        }
        $add('Server', 'Queue', null, (string) config('queue.default'));
        $add('Server', 'Sessions', null, (string) config('session.driver'));
        $mail = (string) config('mail.default');
        $add('Server', 'E-mail sending', ! in_array($mail, ['log', 'array'], true), $mail === 'log' ? 'not set up (Administration → E-mail)' : $mail);

        $url = (string) config('app.url');
        $add('Application', 'APP_URL', str_starts_with($url, 'https://'), $url);
        $add('Application', 'APP_ENV / APP_DEBUG', config('app.env') === 'production' && ! config('app.debug'), config('app.env') . ' / ' . (config('app.debug') ? 'debug ON' : 'debug off'));
        $add('Application', 'APP_KEY', (string) config('app.key') !== '', (string) config('app.key') !== '' ? 'set (kept in every backup)' : 'missing');

        return $c;
    }
}
