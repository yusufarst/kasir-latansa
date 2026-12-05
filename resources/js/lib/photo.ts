// Browser-side photo shrink of COMMON-STANDARD §3.7: JPG, PNG or WebP the browser can decode are drawn on
// white with the long edge at most 2400 px and exported as JPEG 0.85, so a large phone photo passes the
// server's 10 MB and 24 megapixel limits. The server re-encodes and strips metadata regardless.

export const PHOTO_MAX_EDGE = 2400;
export const PHOTO_MAX_BYTES = 10 * 1024 * 1024;
const JPEG_QUALITY = 0.85;
const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const ACCEPTED_EXTENSIONS = /\.(jpe?g|png|webp)$/i;

export const PHOTO_ACCEPT = ACCEPTED_TYPES.join(',');
export const PHOTO_FORMAT_ERROR = 'Format foto harus JPG, PNG, atau WebP.';
export const PHOTO_SIZE_ERROR = 'Ukuran foto maksimal 10 MB. Pilih foto lain.';

/** A refusal with the Indonesian message to show inline. */
export class PhotoError extends Error {}

/** Output size: the long edge is capped at `max`, smaller photos keep their size, the aspect ratio holds. */
export function targetSize(width: number, height: number, max = PHOTO_MAX_EDGE): { width: number; height: number } {
    const long = Math.max(width, height);
    if (long <= max) return { width, height };
    const scale = max / long;
    return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

function isAcceptedType(file: File): boolean {
    return file.type !== '' ? ACCEPTED_TYPES.includes(file.type) : ACCEPTED_EXTENSIONS.test(file.name);
}

function jpegName(name: string): string {
    const base = name.replace(/\.[^./\\]+$/, '');
    return `${base || 'foto'}.jpg`;
}

function toJpeg(canvas: HTMLCanvasElement): Promise<Blob | null> {
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
}

/** Returns the file to upload, or throws PhotoError with the inline message. */
export async function shrinkPhoto(file: File): Promise<File> {
    if (!isAcceptedType(file)) throw new PhotoError(PHOTO_FORMAT_ERROR);

    try {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        try {
            const { width, height } = targetSize(bitmap.width, bitmap.height);
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            if (!ctx) throw new Error('no 2d context');
            ctx.fillStyle = 'white';
            ctx.fillRect(0, 0, width, height);
            ctx.drawImage(bitmap, 0, 0, width, height);
            const blob = await toJpeg(canvas);
            if (!blob) throw new Error('encode failed');
            return new File([blob], jpegName(file.name), { type: 'image/jpeg', lastModified: Date.now() });
        } finally {
            bitmap.close();
        }
    } catch {
        // The browser cannot decode or shrink it: send the original, only when the server would accept the size.
        if (file.size > PHOTO_MAX_BYTES) throw new PhotoError(PHOTO_SIZE_ERROR);
        return file;
    }
}
