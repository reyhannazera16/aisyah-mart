/**
 * Siapkan gambar bukti untuk diunggah. File asli selalu dikirim (arsip); untuk format yang tidak bisa dibaca server
 * (HEIC/HEIF dari iPhone, TIFF dari scanner) dibuat juga salinan JPEG di browser.
 * Library konversi dimuat hanya saat dibutuhkan agar halaman tetap ringan.
 */
export const PROOF_ACCEPT = 'image/*,.heic,.heif,.tif,.tiff,.jfif,.avif';

const ext = (name: string) => name.split('.').pop()?.toLowerCase() ?? '';

export const isHeic = (f: File) => ['heic', 'heif'].includes(ext(f.name)) || /image\/hei[cf]/.test(f.type);
export const isTiff = (f: File) => ['tif', 'tiff'].includes(ext(f.name)) || f.type === 'image/tiff';
export const isImage = (f: File) => f.type.startsWith('image/') || isHeic(f) || isTiff(f) || ['jfif', 'avif', 'bmp'].includes(ext(f.name));

export type PreparedImage = { original: File; converted: File | null; preview: string };

async function heicToJpeg(file: File): Promise<Blob> {
    const { default: heic2any } = await import('heic2any');
    const out = await heic2any({ blob: file, toType: 'image/jpeg', quality: 0.92 });
    return Array.isArray(out) ? out[0] : out;
}

async function tiffToJpeg(file: File): Promise<Blob> {
    const UTIF = (await import('utif')).default;
    const buf = await file.arrayBuffer();
    const ifds = UTIF.decode(buf);
    UTIF.decodeImage(buf, ifds[0]);
    const rgba = UTIF.toRGBA8(ifds[0]);
    const { width, height } = ifds[0];
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('Canvas tidak tersedia');
    ctx.putImageData(new ImageData(new Uint8ClampedArray(rgba), width, height), 0, 0);
    return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Gagal konversi TIFF'))), 'image/jpeg', 0.92));
}

export async function prepareImage(file: File): Promise<PreparedImage> {
    let converted: File | null = null;
    if (isHeic(file) || isTiff(file)) {
        try {
            const blob = isHeic(file) ? await heicToJpeg(file) : await tiffToJpeg(file);
            converted = new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
        } catch {
            throw new Error(`${file.name}: gambar ${isHeic(file) ? 'HEIC' : 'TIFF'} tidak bisa dikonversi di browser ini. Coba simpan sebagai JPG.`);
        }
    }
    return { original: file, converted, preview: URL.createObjectURL(converted ?? file) };
}
