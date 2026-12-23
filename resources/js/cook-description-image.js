const COOK_DESCRIPTION_IMAGE_MAX_BYTES = 2 * 1024 * 1024;
const COOK_DESCRIPTION_IMAGE_MAX_WIDTH = 1920;
const COOK_DESCRIPTION_IMAGE_MAX_HEIGHT = 1920;

export const COOK_DESCRIPTION_UPLOAD_SELECTOR = '[data-cook-description-image-upload]';

const IMAGE_EXTENSIONS = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif']);

export function isImageUploadFile(file) {
    if (! (file instanceof File)) {
        return false;
    }

    if (file.type.startsWith('image/')) {
        return true;
    }

    if (file.type !== '' && file.type !== 'application/octet-stream') {
        return false;
    }

    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';

    return IMAGE_EXTENSIONS.has(extension);
}

export function cookDescriptionImageFileSignature(file) {
    return `${file.name}:${file.size}:${file.type}:${file.lastModified}`;
}

function swapExtension(filename, extension) {
    const base = filename.replace(/\.[^.]+$/, '') || 'image';

    return `${base}.${extension}`;
}

function scaleDimensions(width, height, maxWidth, maxHeight) {
    const scale = Math.min(1, maxWidth / width, maxHeight / height);

    return {
        width: Math.max(1, Math.round(width * scale)),
        height: Math.max(1, Math.round(height * scale)),
    };
}

async function loadImageSource(file) {
    const preferImageElement = typeof createImageBitmap !== 'function'
        || (navigator.maxTouchPoints > 0 && file.type === 'image/jpeg');

    if (! preferImageElement && typeof createImageBitmap === 'function') {
        try {
            const bitmap = await createImageBitmap(file, {
                imageOrientation: 'from-image',
            });

            return {
                draw(ctx, width, height) {
                    ctx.drawImage(bitmap, 0, 0, width, height);
                },
                width: bitmap.width,
                height: bitmap.height,
                close() {
                    bitmap.close?.();
                },
            };
        } catch {
            // Fall back to Image() below.
        }
    }

    const url = URL.createObjectURL(file);

    try {
        const image = await new Promise((resolve, reject) => {
            const element = new Image();
            element.onload = () => resolve(element);
            element.onerror = () => reject(new Error('Could not read this image.'));
            element.src = url;
        });

        return {
            draw(ctx, width, height) {
                ctx.drawImage(image, 0, 0, width, height);
            },
            width: image.naturalWidth,
            height: image.naturalHeight,
            close() {},
        };
    } finally {
        URL.revokeObjectURL(url);
    }
}

async function encodeUnderBudget(canvas) {
    // Default canvas PNG preserves transparency. PNG ignores the quality parameter.
    while (true) {
        const blob = await new Promise((resolve) => canvas.toBlob(resolve));

        if (! blob?.size || blob.size <= COOK_DESCRIPTION_IMAGE_MAX_BYTES) {
            return blob?.size ? blob : null;
        }

        const scale = Math.sqrt(COOK_DESCRIPTION_IMAGE_MAX_BYTES / blob.size) * 0.95;
        const next = document.createElement('canvas');
        next.width = Math.max(1, Math.floor(canvas.width * scale));
        next.height = Math.max(1, Math.floor(canvas.height * scale));

        if (next.width === canvas.width && next.height === canvas.height) {
            return null;
        }

        next.getContext('2d').drawImage(canvas, 0, 0, next.width, next.height);
        canvas = next;
    }
}

export async function optimizeCookDescriptionImage(file) {
    if (! isImageUploadFile(file)) {
        return file;
    }

    if (file.type === 'image/gif') {
        if (file.size <= COOK_DESCRIPTION_IMAGE_MAX_BYTES) {
            return file;
        }

        throw new Error('GIF images must be 2 MB or smaller.');
    }

    const source = await loadImageSource(file);

    try {
        const { width, height } = scaleDimensions(
            source.width,
            source.height,
            COOK_DESCRIPTION_IMAGE_MAX_WIDTH,
            COOK_DESCRIPTION_IMAGE_MAX_HEIGHT,
        );

        if (file.size <= COOK_DESCRIPTION_IMAGE_MAX_BYTES && width === source.width && height === source.height
            && ['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            return file;
        }

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;

        const context = canvas.getContext('2d');

        if (! context) {
            throw new Error('Could not process this image.');
        }

        source.draw(context, width, height);

        const encoded = await encodeUnderBudget(canvas);

        if (! encoded) {
            throw new Error('This image could not be reduced below 2 MB. Try a smaller photo.');
        }

        return new File(
            [encoded],
            swapExtension(file.name, 'png'),
            { type: encoded.type, lastModified: Date.now() },
        );
    } finally {
        source.close();
    }
}

export function isCookDescriptionImageInput(input) {
    return input instanceof HTMLInputElement
        && input.type === 'file'
        && Boolean(input.closest(COOK_DESCRIPTION_UPLOAD_SELECTOR));
}
