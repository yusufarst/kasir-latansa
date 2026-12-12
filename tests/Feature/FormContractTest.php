<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\ContractForms;

/*
 * FT-CONTRACT-02 (COMMON-GAP-002): contracts/forms.json is the request schema of every write route, generated from
 * the validation code. The test regenerates it: a rule, limit, allowed value or message changed in the code without
 * the contract, or a write route without an entry, fails here.
 * Regenerate: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-02
 */

describe('FT-CONTRACT-02 forms contract', function () {
    it('equals the validation code of every write route', function () {
        $text = ContractForms::text();
        if (env('KASIR_WRITE_CONTRACTS')) {
            file_put_contents(base_path(ContractForms::PATH), $text);
        }
        expect(file_get_contents(base_path(ContractForms::PATH)))->toBe($text, 'contracts/forms.json is stale: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-02');
    });

    it('has an entry for every write route of the application and of the actions contract', function () {
        $forms = json_decode((string) file_get_contents(base_path(ContractForms::PATH)), true, flags: JSON_THROW_ON_ERROR)['routes'];
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => $r->getName() !== null && array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [])
            ->map(fn ($r) => $r->getName())->values()->all();
        expect(array_diff($writes, array_keys($forms)))->toBe([]);
        $contract = json_decode((string) file_get_contents(base_path('contracts/actions.json')), true, flags: JSON_THROW_ON_ERROR)['routes'];
        $cut = collect(json_decode((string) file_get_contents(base_path('contracts/cuts.json')), true)['cuts'])->flatMap(fn ($c) => $c['routes'])->all();
        foreach ($contract as $name => $route) {
            if (in_array($route['m'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && ! in_array($name, $cut, true)) {
                expect($forms)->toHaveKey($name);
                expect($forms[$name]['method'])->toBe($route['m'])->and($forms[$name]['path'])->toBe($route['path']);
            }
        }
    });

    it('reads limits, allowed values and messages from the code (sample routes)', function () {
        $forms = json_decode((string) file_get_contents(base_path(ContractForms::PATH)), true, flags: JSON_THROW_ON_ERROR)['routes'];
        expect($forms['categories.store']['fields']['name'])->toMatchArray(['required' => true, 'type' => 'string', 'max' => 60])
            ->and($forms['categories.store']['fields']['client_uuid'])->toMatchArray(['required' => true, 'type' => 'uuid']);
        expect($forms['stock.issue.store']['fields']['reason']['in'] ?? [])->toContain('retur_pemasok');
    });
});
