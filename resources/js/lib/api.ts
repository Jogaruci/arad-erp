/**
 * Small JSON helpers for requests that must not reload the page
 * (search, attribute window, saving filters). Uses Laravel's XSRF cookie.
 */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export class ApiError extends Error {
    constructor(
        public status: number,
        message: string,
    ) {
        super(message);
    }
}

async function request<T>(method: string, url: string, body?: unknown, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        method,
        signal,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
            ...(body !== undefined && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body instanceof FormData ? body : body !== undefined ? JSON.stringify(body) : undefined,
    });

    if (response.status === 401 || response.status === 419) {
        window.location.reload(); // session expired
    }
    if (!response.ok) {
        let message = `Request failed (${response.status})`;
        try {
            const data = await response.json();
            message = data.message || message;
        } catch {
            /* not JSON */
        }
        throw new ApiError(response.status, message);
    }
    return (await response.json()) as T;
}

export function getJson<T>(url: string, params: Record<string, unknown> = {}, signal?: AbortSignal): Promise<T> {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value === null || value === undefined || value === '' || value === false) continue;
        query.set(key, value === true ? '1' : String(value));
    }
    const qs = query.toString();
    return request<T>('GET', qs ? `${url}?${qs}` : url, undefined, signal);
}

export function sendJson<T>(method: 'POST' | 'PUT' | 'PATCH' | 'DELETE', url: string, body: unknown = {}): Promise<T> {
    return request<T>(method, url, body);
}

/** POST a multipart form (file upload) and read a JSON answer. */
export function sendForm<T>(url: string, form: FormData): Promise<T> {
    return request<T>('POST', url, form);
}
