import { afterEach, expect, it, vi } from 'vitest';
import { optimizeCookDescriptionImage } from './cook-description-image';

afterEach(() => vi.unstubAllGlobals());

function mockCanvas(width, height) {
    const toBlob = vi.fn((callback, type = 'image/png') => callback(new Blob(['image'], { type })));
    vi.stubGlobal('createImageBitmap', async () => ({ width, height }));
    vi.stubGlobal('navigator', { maxTouchPoints: 0 });
    vi.stubGlobal('document', {
        createElement: () => ({ toBlob, getContext: () => ({ drawImage: vi.fn() }) }),
    });

    return toBlob;
}

it.each(['jpeg', 'webp', 'png'])('uses default canvas PNG for resized %s uploads', async (format) => {
    const encode = mockCanvas(4000, 3000);
    const file = new File(['x'], 'photo.' + format, { type: 'image/' + format });
    const image = await optimizeCookDescriptionImage(file);
    expect(encode).toHaveBeenCalledWith(expect.any(Function));
    expect(image.type).toBe('image/png');
    expect(image.name).toBe('photo.png');
});

it('downscales again when the first PNG exceeds 2 MiB', async () => {
    const encode = mockCanvas(4000, 3000);
    encode.mockImplementationOnce((callback) => callback(new Blob([new Uint8Array(2097153)], { type: 'image/png' })));
    const image = await optimizeCookDescriptionImage(new File(['x'], 'photo.jpg', { type: 'image/jpeg' }));
    expect(encode).toHaveBeenCalledTimes(2);
    expect(encode.mock.contexts[1].width).toBeLessThan(1920);
    expect(image.size).toBeLessThanOrEqual(2097152);
});

it.each(['png', 'jpeg', 'webp', 'gif'])('keeps small %s uploads unchanged', async (format) => {
    const encode = mockCanvas(640, 480);
    const file = new File(['x'], 'photo.' + format, { type: 'image/' + format });
    expect(await optimizeCookDescriptionImage(file)).toBe(file);
    expect(encode).not.toHaveBeenCalled();
});
