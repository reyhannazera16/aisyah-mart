/** fetch JSON dengan CSRF (cookie XSRF-TOKEN Laravel) & pesan error yang ramah. */
function xsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

export class HttpError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

export async function postJson<T>(url: string, body: unknown, headers: Record<string, string> = {}): Promise<T> {
    const res = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrf(),
            ...headers,
        },
        body: JSON.stringify(body),
        credentials: 'same-origin',
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const first = data.errors ? (Object.values(data.errors)[0] as string[])?.[0] : null;
        const msg =
            res.status === 419
                ? 'Sesi kedaluwarsa, muat ulang halaman.'
                : res.status === 403
                  ? 'Anda tidak memiliki izin.'
                  : (first ?? data.message ?? 'Terjadi kesalahan.');
        throw new HttpError(msg, res.status, data.errors ?? {});
    }
    return data as T;
}

export async function getJson<T>(url: string): Promise<T> {
    const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!res.ok) throw new HttpError('Gagal memuat data.', res.status);
    return res.json();
}

/** Kirim multipart/form-data (upload file) dengan CSRF & pesan error yang sama seperti postJson. */
export async function postForm<T>(url: string, body: FormData): Promise<T> {
    const res = await fetch(url, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        body,
        credentials: 'same-origin',
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const first = data.errors ? (Object.values(data.errors)[0] as string[])?.[0] : null;
        const msg =
            res.status === 413
                ? 'File terlalu besar untuk server.'
                : res.status === 419
                  ? 'Sesi kedaluwarsa, muat ulang halaman.'
                  : res.status === 403
                    ? 'Anda tidak memiliki izin.'
                    : (first ?? data.message ?? 'Terjadi kesalahan.');
        throw new HttpError(msg, res.status, data.errors ?? {});
    }
    return data as T;
}
