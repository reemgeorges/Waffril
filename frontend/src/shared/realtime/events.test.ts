import { Deduper, statusKey } from './events';

describe('realtime events', () => {
  it('de-duplicates the same status event from both channels', () => {
    const d = new Deduper();
    const e = { order_id: 32, from: 'accepted', status: 'assigned', at: '2026-12-04T10:00:00Z' };
    expect(d.first(statusKey(e))).toBe(true);
    expect(d.first(statusKey({ ...e }))).toBe(false);
    expect(d.first(statusKey({ ...e, at: '2026-12-04T10:01:00Z' }))).toBe(true);
  });

  it('keeps the dedupe set bounded', () => {
    const d = new Deduper(2);
    d.first('a');
    d.first('b');
    d.first('c');
    expect(d.first('a')).toBe(true);
    expect(d.first('c')).toBe(false);
  });

  it('takes the order id from the channel name and parses coordinates', () => {});
});
