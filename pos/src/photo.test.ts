// Slice 10 (PRM-1; Q-131, Q-149): a picked photo is cropped to its centre square and
// re-compressed to at most 204800 bytes before it is sent (the server refuses anything else).
//
// `./photo` exports, apart from the browser's image decoding and canvas (which jsdom lacks):
//   MAX_PHOTO_BYTES = 204800
//   squarePhoto(
//     image: { width: number; height: number },
//     encode: (crop: { x: number; y: number; size: number }, quality: number) => Promise<Uint8Array>,
//   ): Promise<Uint8Array>
// It takes the largest centred square of the image (x and y rounded down) and asks `encode` for
// that square at a falling quality, starting high, until the bytes fit in MAX_PHOTO_BYTES; it
// resolves to the first bytes that fit, and rejects when even its lowest quality does not fit.
// The My profile dialog sends the result as the photo (Profile.test.tsx).
import { describe, expect, it, vi } from "vitest";
import { MAX_PHOTO_BYTES, squarePhoto } from "./photo";

type Crop = { x: number; y: number; size: number };

/** An encoder whose first `tooBig` answers are `big` bytes and the rest `small` bytes. */
function encoder(tooBig: number, big: number, small: number) {
  let calls = 0;
  return vi.fn(async (_crop: Crop, _quality: number) => new Uint8Array(calls++ < tooBig ? big : small));
}

describe("Profile photo (slice 10)", () => {
  it("test_PRM_1_my_profile_photo_cropped_square_and_at_most_200kb", async () => {
    expect(MAX_PHOTO_BYTES).toBe(204_800);

    // The centre square: landscape, portrait, odd sizes and an already square image.
    for (const [width, height, crop] of [
      [1200, 800, { x: 200, y: 0, size: 800 }],
      [600, 900, { x: 0, y: 150, size: 600 }],
      [1001, 800, { x: 100, y: 0, size: 800 }],
      [640, 641, { x: 0, y: 0, size: 640 }],
      [500, 500, { x: 0, y: 0, size: 500 }],
    ] as [number, number, Crop][]) {
      const encode = encoder(0, 1000, 1000);
      const bytes = await squarePhoto({ width, height }, encode);
      expect(bytes.length).toBe(1000);
      expect(encode).toHaveBeenCalledTimes(1);
      expect([width, height, encode.mock.calls[0][0]]).toEqual([width, height, crop]);
    }

    // Too big at the first qualities: compressed again, always the same square, until it fits.
    const encode = encoder(2, 350_000, 150_000);
    const bytes = await squarePhoto({ width: 3000, height: 4000 }, encode);
    expect(bytes.length).toBe(150_000);
    expect(bytes.length).toBeLessThanOrEqual(MAX_PHOTO_BYTES);
    expect(encode).toHaveBeenCalledTimes(3);
    const qualities = encode.mock.calls.map((c) => c[1]);
    for (let i = 1; i < qualities.length; i++) expect(qualities[i]).toBeLessThan(qualities[i - 1]);
    for (const [crop] of encode.mock.calls) expect(crop).toEqual({ x: 0, y: 500, size: 3000 });

    // Exactly 204800 bytes fits at once; one byte more is compressed again.
    const exact = encoder(0, MAX_PHOTO_BYTES, MAX_PHOTO_BYTES);
    expect((await squarePhoto({ width: 800, height: 800 }, exact)).length).toBe(MAX_PHOTO_BYTES);
    expect(exact).toHaveBeenCalledTimes(1);
    const over = encoder(1, MAX_PHOTO_BYTES + 1, 100_000);
    expect((await squarePhoto({ width: 800, height: 800 }, over)).length).toBe(100_000);
    expect(over).toHaveBeenCalledTimes(2);

    // Never fits: refused, so nothing too big is ever sent.
    const never = encoder(Number.POSITIVE_INFINITY, 300_000, 300_000);
    await expect(squarePhoto({ width: 800, height: 800 }, never)).rejects.toBeTruthy();
    expect(never.mock.calls.length).toBeGreaterThan(1);
  });
});
