import { describe, expect, it } from 'vite-plus/test';
import { parsePickerTime } from '@/lib/collection-field-types/parsers';
import { datePickerFormat } from '@/lib/date-picker';

describe('the shared date-picker clock', () => {
    it('round-trips a localized date-time without shifting its wall clock', () => {
        const { format, parse } = datePickerFormat('de', true);

        expect(format('2099-12-31T14:25')).toBe('31.12.2099 14:25');
        expect(parse('31.12.2099 14:25')).toBe('2099-12-31T14:25');
        expect(parse('31.12.2099 24:00')).toBeNull();
    });

    it('keeps second precision only for fields configured to use it', () => {
        expect(parsePickerTime('9:03')).toBe('09:03');
        expect(parsePickerTime('9:03:05', true)).toBe('09:03:05');
        expect(parsePickerTime('09:03:05')).toBeNull();
        expect(parsePickerTime('09:03:60', true)).toBeNull();
    });
});
