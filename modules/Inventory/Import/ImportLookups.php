<?php

declare(strict_types=1);

namespace Modules\Inventory\Import;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Finds (or creates) dictionary entries during an import and remembers them,
 * so 3000+ rows do not query the same manufacturer or package again and again.
 */
final class ImportLookups
{
    /** @var array<string, array<string, int|null>> */
    private array $cache = [];

    /** @var array<string, list<string>> */
    private array $created = ['manufacturers' => [], 'packages' => []];

    /** @var array<int, list<int>> */
    private array $assigned = [];

    /** @var array<string, object|null> */
    private array $attributes = [];

    /** Old system has manufacturer numbers only: "Manufacturer 78" until the names list is loaded (Import > Manufacturer names). */
    public function manufacturer(?string $legacyId): ?int
    {
        if ($legacyId === null || $legacyId === '') {
            return null;
        }

        return $this->cache['m'][$legacyId] ??= (function () use ($legacyId): int {
            $id = DB::table('inv_manufacturer_legacy_ids')->where('legacy_id', $legacyId)->value('manufacturer_id');
            if ($id !== null) {
                return (int) $id;
            }
            $name = "Manufacturer {$legacyId}";
            $id = DB::table('inv_manufacturers')->whereRaw('lower(name) = lower(?)', [$name])->value('id');
            if ($id === null) {
                $this->created['manufacturers'][] = $name;
                $id = DB::table('inv_manufacturers')->insertGetId(['name' => $name]);
            }
            DB::table('inv_manufacturer_legacy_ids')->insert(['legacy_id' => $legacyId, 'manufacturer_id' => $id]);

            return (int) $id;
        })();
    }

    public function package(?string $name): ?int
    {
        $name = $name !== null ? mb_substr(trim($name), 0, 60) : null;
        if ($name === null || $name === '') {
            return null;
        }
        $key = mb_strtolower($name);

        return $this->cache['p'][$key] ??= (function () use ($name): int {
            $id = DB::table('inv_packages')->whereRaw('lower(name) = lower(?)', [$name])->value('id');
            if ($id !== null) {
                return (int) $id;
            }
            $this->created['packages'][] = $name;

            return (int) DB::table('inv_packages')->insertGetId(['name' => $name, 'sort' => 900]);
        })();
    }

    public function mounting(?string $name): ?int
    {
        return $name === null ? null : ($this->cache['mt'][$name] ??= $this->byName('inv_mounting_types', $name));
    }

    public function packing(?string $name): ?int
    {
        return $name === null ? null : ($this->cache['pt'][$name] ??= $this->byName('inv_packing_types', $name));
    }

    public function attribute(string $code): ?object
    {
        if (! array_key_exists($code, $this->attributes)) {
            $this->attributes[$code] = DB::table('inv_attribute_definitions')->where('code', $code)
                ->first(['id', 'code', 'data_type', 'unit']);
        }

        return $this->attributes[$code];
    }

    /**
     * @param Closure(): list<int> $load
     * @return list<int>
     */
    public function assignedAttributes(int $categoryId, Closure $load): array
    {
        return $this->assigned[$categoryId] ??= $load();
    }

    public function addAssigned(int $categoryId, int $attributeId): void
    {
        $this->assigned[$categoryId][] = $attributeId;
    }

    /** @return array<string, list<string>> */
    public function created(): array
    {
        return $this->created;
    }

    private function byName(string $table, string $name): int
    {
        $id = DB::table($table)->whereRaw('lower(name) = lower(?)', [$name])->value('id');

        return (int) ($id ?? DB::table($table)->insertGetId(['name' => $name, 'sort' => 900]));
    }
}
