<?php

use App\Support\Barcode\Code128;
use App\Support\Barcode\Ean13;
use App\Support\Barcode\ReceiptCode;
use App\Support\Barcode\SvgBarcode;

/*
 * The barcode encoders behind labels and the receipt code (FT-PROD-01 label part, CAP-16, CAP-25). The vectors
 * were decoded back with an independent decoder (zxing-cpp) when they were written, and the checksums follow the
 * Code 128 rule: (start + sum of value x position) mod 103.
 */

describe('Code128', function () {
    it('has a standard table: 106 symbols of 11 modules and a 13 module stop', function () {
        $patterns = Code128::patterns();
        expect($patterns)->toHaveCount(107);
        foreach ($patterns as $value => $widths) {
            $total = array_sum(array_map('intval', str_split($widths)));
            expect($total)->toBe($value === 106 ? 13 : 11, "symbol $value");
            expect(strlen($widths))->toBe($value === 106 ? 7 : 6);
        }
        expect(count(array_unique($patterns)))->toBe(107);
    });

    it('encodes the known vectors with the right checksum', function () {
        // ABC in set B: 104 + 33*1 + 34*2 + 35*3 = 310, 310 mod 103 = 1.
        expect(Code128::symbols('ABC'))->toBe([104, 33, 34, 35, 1]);
        // 12345678 in set C: 105 + 12*1 + 34*2 + 56*3 + 78*4 = 665, 665 mod 103 = 47.
        expect(Code128::symbols('12345678'))->toBe([105, 12, 34, 56, 78, 47]);
        // Letters in B, then the six digits as three pairs in C.
        expect(Code128::symbols('P000123'))->toBe([104, 48, 99, 0, 1, 23, 57]);
        // A sale number without dashes: LTS1 in B, the date and the sequence as five pairs in C.
        expect(Code128::symbols('LTS12612050007'))->toBe([104, 44, 52, 51, 17, 99, 26, 12, 5, 0, 7, 82]);
        // A single character and an odd run of digits stay in B.
        expect(Code128::symbols('a'))->toBe([104, 65, 66]);
    });

    it('draws the exact bars of a known vector', function () {
        expect(Code128::bits('ABC'))->toBe('11010010000101000110001000101100010001000110110011011001100011101011');
        expect(Code128::bits('12345678'))->toBe('1101001110010110011100100010110001110001011011000010100100011101101100011101011');
    });

    it('is as wide as 11 modules per symbol plus the 13 module stop, and the shortest of the two sets', function () {
        foreach (['ABC', '12345678', 'P000123', 'LTS12612050007', 'Hello World', 'ab-12', '0123456789012'] as $text) {
            expect(strlen(Code128::bits($text)))->toBe(Code128::modules($text));
            expect(Code128::modules($text))->toBe(11 * count(Code128::symbols($text)) + 13);
        }
        // Digits in pairs: 13 digits take 1 start + 1 B digit + switch + 6 pairs + check = 10 symbols.
        expect(count(Code128::symbols('0123456789012')))->toBeLessThanOrEqual(10);
        // 16 digits are all pairs.
        expect(count(Code128::symbols('1234567890123456')))->toBe(1 + 8 + 1);
    });

    it('starts with a start symbol, ends with the stop and keeps the checksum in range', function () {
        foreach (['x', 'Kertas A4', '9999999999', '~ !'] as $text) {
            $symbols = Code128::symbols($text);
            expect($symbols[0])->toBeIn([Code128::START_B, Code128::START_C]);
            expect(end($symbols))->toBeLessThan(103);
            expect(str_ends_with(Code128::bits($text), '1100011101011'))->toBeTrue();
        }
    });

    it('accepts printable ASCII only', function () {
        expect(Code128::supports('P000123'))->toBeTrue();
        expect(Code128::supports('a b~'))->toBeTrue();
        expect(Code128::supports(''))->toBeFalse();
        expect(Code128::supports("tab\t"))->toBeFalse();
        expect(Code128::supports('Kertas é'))->toBeFalse();
        expect(Code128::supports(str_repeat('9', 81)))->toBeFalse();
        expect(fn () => Code128::symbols('é'))->toThrow(InvalidArgumentException::class);
    });
});

describe('Ean13', function () {
    it('checks the GS1 check digit', function () {
        expect(Ean13::isEan13('4006381333931'))->toBeTrue();
        expect(Ean13::isEan13('5901234123457'))->toBeTrue();
        expect(Ean13::isEan13('4006381333932'))->toBeFalse();
        expect(Ean13::isEan13('400638133393'))->toBeFalse();
        expect(Ean13::isEan13('40063813339a1'))->toBeFalse();
        expect(Ean13::isUpcA('036000291452'))->toBeTrue();
        expect(Ean13::isUpcA('036000291453'))->toBeFalse();
        expect(Ean13::check('400638133393'))->toBe(1);
    });

    it('draws the 95 modules of a known EAN-13', function () {
        $bits = Ean13::bits('4006381333931');
        expect($bits)->toHaveLength(Ean13::MODULES);
        expect($bits)->toBe('10100011010100111010111101111010001001011001101010100001010000101000010111010010000101100110101');
        // UPC-A is the EAN-13 with a leading zero, so both write the same bars.
        expect(Ean13::bits('0036000291452'))->toBe(Ean13::bits('0'.'036000291452'));
        expect(fn () => Ean13::bits('4006381333932'))->toThrow(InvalidArgumentException::class);
    });
});

describe('SvgBarcode', function () {
    it('sizes the svg in millimetres from the module width', function () {
        $svg = SvgBarcode::render('1011', 250, 10_000, 10);
        // 4 modules plus two quiet zones of 10 at 0.25 mm = 6 mm wide, 10 mm high.
        expect($svg)->toContain('width="6mm"')->toContain('height="10mm"')->toContain('viewBox="0 0 24 1"')
            ->toContain('shape-rendering="crispEdges"')->toContain('d="M10 0h1v1h-1zM12 0h2v1h-2z"')->toContain('fill="#000"');
        expect(SvgBarcode::mm(375))->toBe('0.375')->and(SvgBarcode::mm(12_000))->toBe('12')->and(SvgBarcode::mm(48_050))->toBe('48.05');
        expect(SvgBarcode::widthUm('1011', 375, 10))->toBe(24 * 375);
    });
});

describe('ReceiptCode', function () {
    it('writes the sale number without dashes as Code 128 at 0.25 mm with 10 mm bars', function () {
        expect(ReceiptCode::fromNumber('LTS1-261205-0007'))->toBe('LTS12612050007');
        $svg = ReceiptCode::svg('LTS1-261205-0007');
        $modules = Code128::modules('LTS12612050007') + 20;
        expect($svg)->toContain('width="'.SvgBarcode::mm($modules * 250).'mm"')->toContain('height="10mm"')
            ->toContain('viewBox="0 0 '.$modules.' 1"');
        // It fits 58 mm paper even for the longest outlet code and a five digit sequence.
        expect(Code128::modules('ABCDEF26120510000') + 20)->toBeLessThanOrEqual(216);
        expect(ReceiptCode::svg('é'))->toBe('');
    });
});
