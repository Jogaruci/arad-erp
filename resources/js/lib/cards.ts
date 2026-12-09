/** Helpers for pictures: SVG files are drawn in the browser and sent to the server as PNG (the server never handles SVG). */

const isSvg = (file: File) => file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);

/**
 * Returns the file as it is, or – for an SVG – a PNG drawn at the given pixel size.
 * With only a width, the height follows the SVG proportions; with both, the picture is stretched to the box (card backgrounds).
 */
export async function pictureFile(file: File, width: number, height?: number): Promise<File> {
    if (!isSvg(file)) return file;
    const text = await file.text();
    const doc = new DOMParser().parseFromString(text, 'image/svg+xml');
    const svg = doc.documentElement;
    if (svg.nodeName.toLowerCase() !== 'svg') throw new Error('This SVG file cannot be read.');
    const vb = (svg.getAttribute('viewBox') ?? '').split(/[\s,]+/).map(Number);
    let ratio = vb.length === 4 && vb[2] > 0 && vb[3] > 0 ? vb[2] / vb[3] : parseFloat(svg.getAttribute('width') ?? '') / parseFloat(svg.getAttribute('height') ?? '');
    if (!isFinite(ratio) || ratio <= 0) ratio = 1;
    const w = Math.round(width);
    const h = Math.round(height ?? width / ratio);
    if (!svg.getAttribute('viewBox') && svg.getAttribute('width') && svg.getAttribute('height')) {
        svg.setAttribute('viewBox', `0 0 ${parseFloat(svg.getAttribute('width')!)} ${parseFloat(svg.getAttribute('height')!)}`);
    }
    svg.setAttribute('width', String(w));
    svg.setAttribute('height', String(h));
    if (height !== undefined) svg.setAttribute('preserveAspectRatio', 'xMidYMid slice');
    const blob = new Blob([new XMLSerializer().serializeToString(svg)], { type: 'image/svg+xml' });
    const url = URL.createObjectURL(blob);
    try {
        const img = await new Promise<HTMLImageElement>((resolve, reject) => {
            const i = new Image();
            i.onload = () => resolve(i);
            i.onerror = () => reject(new Error('This SVG file cannot be drawn (external pictures or fonts inside it are not supported).'));
            i.src = url;
        });
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        canvas.getContext('2d')!.drawImage(img, 0, 0, w, h);
        const png = await new Promise<Blob>((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Drawing failed.'))), 'image/png'));
        return new File([png], file.name.replace(/\.svg$/i, '') + '.png', { type: 'image/png' });
    } finally {
        URL.revokeObjectURL(url);
    }
}

export const MM_PX_600DPI = 600 / 25.4;
