import { getDocument } from '@/lib/pdfjs';

/**
 * Print a file the server streamed after the document-PIN check, through the browser's own print window (printer,
 * copies, paper size, page range). The file is first laid out as ordinary pages in a hidden same-origin frame:
 * Edge and Chrome do not reliably print a PDF from a hidden frame (their PDF viewer never starts there), while an
 * ordinary page always prints.
 *   PDF        → every page drawn with PDF.js as an image, one page per sheet
 *   PNG / JPG  → the image, fitted to the sheet
 *   Word       → laid out by docx-preview, the way the document viewer shows it, with the document's margins
 */
export type PrintableKind = 'pdf' | 'image' | 'docx';

/** PDF points are 1/72 inch: 2.5× draws each page at 180 dpi, sharp on paper without huge images */
const PDF_SCALE = 2.5;

export function printableKind(contentType: string, fileName = ''): PrintableKind | null {
    const type = contentType.toLowerCase();
    const ext = fileName.toLowerCase().split('.').pop() ?? '';

    if (type.includes('pdf') || ext === 'pdf') {
        return 'pdf';
    }

    if (type.startsWith('image/') || ['png', 'jpg', 'jpeg'].includes(ext)) {
        return 'image';
    }

    if (type.includes('wordprocessingml') || ext === 'docx') {
        return 'docx';
    }

    return null;
}

/** PDF pages and images: one picture per sheet, fitted to whatever paper size is chosen (they carry their own margins) */
const SHEET_CSS = `
    @page { margin: 0; }
    html, body { margin: 0; padding: 0; background: #fff; }
    .sheet { height: 100vh; display: flex; align-items: center; justify-content: center; overflow: hidden; break-after: page; page-break-after: always; break-inside: avoid; }
    .sheet:last-child { break-after: auto; page-break-after: auto; }
    .sheet img { display: block; max-width: 100%; max-height: 100%; }
`;

/**
 * Word documents flow over as many sheets as they need: the document's own margins become the page margins (so
 * every sheet has them, not only the first), and the on-screen page frame (grey backdrop, shadow) is dropped.
 */
function docxCss(doc: Document): string {
    const section = doc.querySelector<HTMLElement>('.docx-wrapper > section.docx');
    const style = section ? doc.defaultView?.getComputedStyle(section) : null;
    const margin = style ? `${style.paddingTop} ${style.paddingRight} ${style.paddingBottom} ${style.paddingLeft}` : '1in';

    return `
        @page { margin: ${margin}; }
        html, body { margin: 0; padding: 0; background: #fff; }
        .docx-wrapper { background: #fff !important; padding: 0 !important; display: block !important; }
        .docx-wrapper > section.docx { margin: 0 !important; padding: 0 !important; width: auto !important; min-height: 0 !important; box-shadow: none !important; break-after: page; page-break-after: always; }
        .docx-wrapper > section.docx:last-child { break-after: auto; page-break-after: auto; }
    `;
}

function canvasToBlob(canvas: HTMLCanvasElement): Promise<Blob> {
    return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('A page could not be drawn.'))), 'image/png'));
}

/** Each PDF page as a PNG object URL, in order */
async function pdfPages(blob: Blob): Promise<string[]> {
    const task = getDocument({ data: new Uint8Array(await blob.arrayBuffer()) });
    const pdf = await task.promise;
    const urls: string[] = [];

    try {
        for (let n = 1; n <= pdf.numPages; n++) {
            const page = await pdf.getPage(n);
            const viewport = page.getViewport({ scale: PDF_SCALE });
            const canvas = document.createElement('canvas');
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);

            if (!canvas.getContext('2d')) {
                throw new Error('This browser cannot draw the document for printing.');
            }

            // Same call as OCR (pdfjs-dist 6); paper is white even where the PDF page is transparent
            await page.render({ canvas, viewport, background: '#ffffff' } as any).promise;
            urls.push(URL.createObjectURL(await canvasToBlob(canvas)));
            page.cleanup();
        }
    } finally {
        await task.destroy();
    }

    return urls;
}

function waitForImages(doc: Document): Promise<void> {
    return Promise.all(Array.from(doc.images).map((img) => (img.complete ? Promise.resolve() : img.decode().catch(() => undefined)))).then(() => undefined);
}

/**
 * Lay the file out in a hidden frame and open the browser's print window. Resolves once the print window was
 * opened (Chrome and Edge wait there until it is closed); rejects when the file cannot be laid out.
 */
export async function printFile(blob: Blob, kind: PrintableKind, title: string): Promise<void> {
    const objectUrls: string[] = [];
    const frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.setAttribute('data-tng-print', '');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
    document.body.appendChild(frame);

    const cleanUp = () => {
        frame.remove();
        objectUrls.forEach((u) => URL.revokeObjectURL(u));
    };

    try {
        const doc = frame.contentDocument;
        const win = frame.contentWindow;

        if (!doc || !win) {
            throw new Error('The print window could not be prepared.');
        }

        doc.open();
        doc.write('<!doctype html><html><head><meta charset="utf-8"><title></title></head><body></body></html>');
        doc.close();
        // The tab title is what some printers show as the job name
        doc.title = title;

        if (kind === 'docx') {
            const { renderAsync } = await import('docx-preview');
            await renderAsync(blob, doc.body, doc.head, { inWrapper: true, breakPages: true, ignoreLastRenderedPageBreak: true });
        } else {
            const pages = kind === 'pdf' ? await pdfPages(blob) : [URL.createObjectURL(blob)];
            objectUrls.push(...pages);

            for (const src of pages) {
                const sheet = doc.createElement('div');
                sheet.className = 'sheet';
                const img = doc.createElement('img');
                img.src = src;
                img.alt = '';
                sheet.appendChild(img);
                doc.body.appendChild(sheet);
            }
        }

        // Added last: docx-preview replaces the styles it finds in the head
        const style = doc.createElement('style');
        style.textContent = kind === 'docx' ? docxCss(doc) : SHEET_CSS;
        doc.head.appendChild(style);
        await waitForImages(doc);

        // Removed once the print window closes (or after a while, if the browser never says so)
        let done = false;
        const finish = () => {
            if (!done) {
                done = true;
                window.setTimeout(cleanUp, 500);
            }
        };
        win.addEventListener('afterprint', finish);
        window.setTimeout(finish, 30 * 60 * 1000);

        win.focus();
        win.print();
    } catch (error) {
        cleanUp();

        throw error;
    }
}

/** Last resort: the file in a new tab, printed from the browser's own viewer */
export function openForPrinting(blob: Blob): boolean {
    const url = URL.createObjectURL(blob);
    const tab = window.open(url, '_blank');
    window.setTimeout(() => URL.revokeObjectURL(url), 10 * 60 * 1000);

    return Boolean(tab);
}
