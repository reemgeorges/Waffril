import { normalizePhone } from './normalize';

describe('normalizePhone', () => {
  it.each([
    ['0912 345 678', '+963912345678'],
    ['912345678', '+963912345678'],
    ['+963 912-345-678', '+963912345678'],
    ['00963912345678', '+963912345678'],
    ['963912345678', '+963912345678'],
    ['٠٩١٢٣٤٥٦٧٨', '+963912345678'],
    ['+44 20 7946 0958', '+442079460958'],
  ])('%s -> %s', (input, expected) => {
    expect(normalizePhone(input)).toBe(expected);
  });

  it.each(['', 'abc', '+0123456789', '12', '+1234567890123456'])('rejects %j', (input) => {
    expect(normalizePhone(input)).toBeNull();
  });
});
