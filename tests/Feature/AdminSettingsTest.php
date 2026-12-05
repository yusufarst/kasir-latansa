<?php

use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Unit;
use App\Support\Catalog\CatalogVersion;
use App\Support\Catalog\ProductWriter;
use App\Support\Catalog\ReferenceData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * FT-ADMIN-01 (settings parts), FT-IDEM-01 and FT-EDIT-01 for SCR-ADMIN-OUTLET, SCR-ADMIN-PAY and
 * SCR-ADMIN-UNITS: outlet and receipt text, the single cash method, units with a decimals lock.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'name' => 'Latansa Satu']);
    $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->cashier = userWithRole('cashier', [$this->outlet]);
});

function adminOutletBody(Outlet $outlet, array $overrides = []): array
{
    $outlet->refresh();

    return $overrides + [
        'name' => $outlet->name,
        'address' => (string) $outlet->address,
        'phone' => (string) $outlet->phone,
        'receipt_header' => (string) $outlet->receipt_header,
        'receipt_footer' => (string) $outlet->receipt_footer,
        'allow_negative_stock' => $outlet->allow_negative_stock,
        'version' => $outlet->version,
    ];
}

function adminCash(): PaymentMethod
{
    return PaymentMethod::query()->where('kind', 'cash')->firstOrFail();
}

function adminNoncash(string $name = 'QRIS'): PaymentMethod
{
    return PaymentMethod::query()->where('name', $name)->firstOrFail();
}

describe('FT-ADMIN-01 (outlet and receipt)', function () {
    it('shows the saved settings with the code and version to the owner only', function () {
        $this->actingAs($this->owner)->get('/admin/outlet')->assertInertia(fn ($p) => $p
            ->component('admin/outlet')
            ->where('outlet.code', 'LTS1')
            ->where('outlet.name', 'Latansa Satu')
            ->where('outlet.allowNegativeStock', false)
            ->where('outlet.version', 1));

        foreach ([$this->admin, $this->cashier] as $user) {
            $this->actingAs($user)->get('/admin/outlet')->assertForbidden();
            $this->actingAs($user)->put('/admin/outlet', adminOutletBody($this->outlet))->assertForbidden();
        }
    });

    it('saves name, address, phone, receipt text and the negative-stock policy with one audit entry', function () {
        $this->actingAs($this->owner)->put('/admin/outlet', adminOutletBody($this->outlet, [
            'name' => '  Latansa Satu Baru ',
            'address' => 'Jl. Contoh 1, Yogyakarta',
            'phone' => '0274-000000',
            'receipt_header' => "Alat tulis lengkap\nBuka setiap hari",
            'receipt_footer' => 'Barang yang sudah dibeli tidak dapat ditukar',
            'allow_negative_stock' => true,
        ]))->assertSessionHasNoErrors();

        $this->outlet->refresh();
        expect($this->outlet)
            ->name->toBe('Latansa Satu Baru')
            ->address->toBe('Jl. Contoh 1, Yogyakarta')
            ->phone->toBe('0274-000000')
            ->receipt_header->toBe("Alat tulis lengkap\nBuka setiap hari")
            ->allow_negative_stock->toBeTrue()
            ->version->toBe(2)
            ->updated_by->toBe($this->owner->id);

        $audit = auditEvents('outlet.updated');
        expect($audit)->toHaveCount(1)
            ->and($audit[0]->subject_label)->toBe('LTS1')
            ->and($audit[0]->data['name'])->toBe(['Latansa Satu', 'Latansa Satu Baru'])
            ->and($audit[0]->data['allow_negative_stock'])->toBe([false, true]);

        $this->get('/admin/outlet')->assertInertia(fn ($p) => $p->hasFlash('toast.message', 'Pengaturan disimpan.')->where('outlet.version', 2));
    });

    it('never changes the outlet code and clears optional fields to null', function () {
        $this->outlet->forceFill(['address' => 'Lama', 'phone' => '1', 'receipt_header' => 'H'])->save();
        $this->actingAs($this->owner)->put('/admin/outlet', adminOutletBody($this->outlet, ['code' => 'HACK', 'address' => '', 'phone' => '', 'receipt_header' => '']))
            ->assertSessionHasNoErrors();

        $this->outlet->refresh();
        expect($this->outlet->code)->toBe('LTS1')
            ->and($this->outlet->address)->toBeNull()
            ->and($this->outlet->phone)->toBeNull()
            ->and($this->outlet->receipt_header)->toBeNull();
    });

    it('validates with field messages and keeps the saved row', function () {
        $this->actingAs($this->owner)->from('/admin/outlet');

        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['name' => '   ']))->assertSessionHasErrors(['name' => 'Nama outlet wajib diisi.']);
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['name' => str_repeat('a', 81)]))->assertSessionHasErrors('name');
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['receipt_header' => str_repeat('h', 201)]))->assertSessionHasErrors('receipt_header');
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['receipt_footer' => str_repeat('f', 201)]))->assertSessionHasErrors('receipt_footer');
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['allow_negative_stock' => null]))->assertSessionHasErrors('allow_negative_stock');
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['receipt_header' => str_repeat('h', 200), 'receipt_footer' => str_repeat('f', 200)]))->assertSessionHasNoErrors();

        expect($this->outlet->fresh()->name)->toBe('Latansa Satu');
    });

    it('refuses a save from a stale form with STALE_VERSION and writes nothing', function () {
        $this->actingAs($this->owner);
        $stale = adminOutletBody($this->outlet);
        $this->put('/admin/outlet', adminOutletBody($this->outlet, ['name' => 'Pertama']))->assertSessionHasNoErrors();

        $this->putJson('/admin/outlet', $stale)->assertStatus(409)->assertJsonPath('error.code', 'STALE_VERSION');
        $this->from('/admin/outlet')->put('/admin/outlet', $stale)->assertSessionHasErrors('form');
        expect($this->outlet->fresh()->name)->toBe('Pertama')->and(auditEvents('outlet.updated'))->toHaveCount(1);
    });

    it('does not bump the version or audit a save that changes nothing', function () {
        $this->actingAs($this->owner)->put('/admin/outlet', adminOutletBody($this->outlet))->assertSessionHasNoErrors();

        expect($this->outlet->fresh()->version)->toBe(1)->and(auditEvents('outlet.updated'))->toHaveCount(0);
    });

    it('prints the test receipt with the saved text at the chosen width, for any signed-in user', function () {
        $this->outlet->forceFill(['address' => 'Jl. Contoh 1', 'receipt_header' => 'Alat tulis lengkap', 'receipt_footer' => 'Sampai jumpa lagi'])->save();

        $r58 = $this->actingAs($this->cashier)->get('/settings/device/test-receipt')->assertOk()->assertSee('STRUK UJI')
            ->assertSee('Latansa Satu')->assertSee('Alat tulis lengkap')->assertSee('Sampai jumpa lagi')->assertSee('Contoh barang A', false);
        expect($r58->getContent())->toContain('size: 58mm auto');
        $r80 = $this->get('/settings/device/test-receipt?width=80')->assertOk();
        expect($r80->getContent())->toContain('size: 80mm auto')->toContain('sekitar 48 karakter');
        expect($this->get('/settings/device/test-receipt?width=99')->getContent())->toContain('size: 58mm auto');
        $this->get('/settings/device')->assertOk()->assertInertia(fn ($p) => $p->component('settings/device'));
        auth()->logout();
        $this->get('/settings/device/test-receipt')->assertRedirect('/login');
    });
});

describe('FT-ADMIN-01 (payment methods)', function () {
    it('lists methods in order with the cash method flagged, to the owner only', function () {
        $this->actingAs($this->owner)->get('/admin/payment-methods')->assertInertia(fn ($p) => $p
            ->component('admin/payment-methods')
            ->where('methods.0.name', 'Tunai')->where('methods.0.isCash', true)->where('methods.0.isActive', true)
            ->where('methods.1.name', 'QRIS')->where('methods.1.isCash', false)->has('methods', 5));
        $this->actingAs($this->admin)->get('/admin/payment-methods')->assertForbidden();
        $this->actingAs($this->cashier)->post('/admin/payment-methods', ['name' => 'X', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
    });

    it('adds a non-cash method once per client_uuid, after the others, with an audit entry', function () {
        $key = (string) Str::uuid();
        $this->actingAs($this->owner)->post('/admin/payment-methods', ['name' => ' GoPay ', 'requires_reference' => true, 'client_uuid' => $key])->assertSessionHasNoErrors();
        $again = $this->post('/admin/payment-methods', ['name' => 'GoPay', 'requires_reference' => true, 'client_uuid' => $key]);
        $again->assertSessionHasNoErrors();

        $rows = PaymentMethod::query()->where('name', 'GoPay')->get();
        expect($rows)->toHaveCount(1)
            ->and($rows[0])->kind->toBe('noncash')->requires_reference->toBeTrue()->is_active->toBeTrue()->sort_order->toBe(5);
        expect(auditEvents('payment_method.created'))->toHaveCount(1);
        $this->get('/admin/payment-methods')->assertInertia(fn ($p) => $p->hasFlash('toast.type', 'info'));

        // The same key for other data is a conflict, never a second row.
        $this->postJson('/admin/payment-methods', ['name' => 'Lain', 'client_uuid' => $key])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(PaymentMethod::query()->count())->toBe(6);
    });

    it('refuses a name already taken in any case, and names over 40 characters', function () {
        $this->actingAs($this->owner)->from('/admin/payment-methods');
        $this->post('/admin/payment-methods', ['name' => 'qris', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors(['name' => 'Nama metode sudah dipakai.']);
        $this->post('/admin/payment-methods', ['name' => str_repeat('a', 41), 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('name');
        $this->post('/admin/payment-methods', ['name' => '  ', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('name');
        $this->post('/admin/payment-methods', ['name' => 'Baru'])->assertSessionHasErrors('client_uuid');
        expect(PaymentMethod::query()->count())->toBe(5);
    });

    it('never creates a second cash method, and the kind cannot be edited', function () {
        $this->actingAs($this->owner);
        $this->post('/admin/payment-methods', ['name' => 'Tunai 2', 'kind' => 'cash', 'client_uuid' => (string) Str::uuid()])->assertSessionHasNoErrors();
        expect(PaymentMethod::query()->where('kind', 'cash')->count())->toBe(1)->and(PaymentMethod::query()->where('name', 'Tunai 2')->value('kind'))->toBe('noncash');

        $cash = adminCash();
        $this->put("/admin/payment-methods/{$cash->id}", ['name' => 'Kas', 'sort_order' => 0, 'kind' => 'noncash', 'version' => $cash->version])->assertSessionHasNoErrors();
        expect($cash->fresh())->kind->toBe('cash')->name->toBe('Kas');

        // The database holds the line even for a direct insert or update.
        expect(fn () => DB::table('payment_methods')->insert(['name' => 'Kas 2', 'kind' => 'cash', 'created_at' => now(), 'updated_at' => now()]))->toThrow(QueryException::class);
    });

    it('edits name, order and the reference flag under the loaded version', function () {
        $qris = adminNoncash();
        $this->actingAs($this->owner)->put("/admin/payment-methods/{$qris->id}", ['name' => 'QRIS Toko', 'sort_order' => 9, 'requires_reference' => true, 'version' => $qris->version])
            ->assertSessionHasNoErrors();

        expect($qris->fresh())->name->toBe('QRIS Toko')->sort_order->toBe(9)->requires_reference->toBeTrue()->version->toBe(2);
        $audit = auditEvents('payment_method.updated');
        expect($audit)->toHaveCount(1)->and($audit[0]->data['name'])->toBe(['QRIS', 'QRIS Toko'])->and($audit[0]->data['sort_order'])->toBe([1, 9]);

        $this->putJson("/admin/payment-methods/{$qris->id}", ['name' => 'Lama', 'sort_order' => 1, 'version' => 1])->assertStatus(409)->assertJsonPath('error.code', 'STALE_VERSION');
        $this->from('/x')->put("/admin/payment-methods/{$qris->id}", ['name' => 'transfer', 'sort_order' => 1, 'version' => 2])->assertSessionHasErrors(['name' => 'Nama metode sudah dipakai.']);
        $this->from('/x')->put("/admin/payment-methods/{$qris->id}", ['name' => 'QRIS Toko', 'sort_order' => 1000, 'version' => 2])->assertSessionHasErrors('sort_order');
        expect($qris->fresh()->name)->toBe('QRIS Toko');
    });

    it('keeps the cash method free of a reference number', function () {
        $cash = adminCash();
        $this->actingAs($this->owner)->from('/x')->put("/admin/payment-methods/{$cash->id}", ['name' => 'Tunai', 'sort_order' => 0, 'requires_reference' => true, 'version' => $cash->version])
            ->assertSessionHasErrors('requires_reference');
        expect($cash->fresh()->requires_reference)->toBeFalse()->and($cash->fresh()->version)->toBe(1);
    });

    it('deactivates and reactivates a non-cash method with an undo toast, history untouched', function () {
        $qris = adminNoncash();
        $this->actingAs($this->owner)->post("/admin/payment-methods/{$qris->id}/toggle")->assertSessionHasNoErrors();
        expect($qris->fresh()->is_active)->toBeFalse()->and($qris->fresh()->version)->toBe(2);
        $this->get('/admin/payment-methods')->assertInertia(fn ($p) => $p
            ->hasFlash('toast.undo.action', 'PM-TOGGLE')->hasFlash('toast.undo.url', route('admin.payment-methods.toggle', $qris)));

        $this->post("/admin/payment-methods/{$qris->id}/toggle")->assertSessionHasNoErrors();
        expect($qris->fresh()->is_active)->toBeTrue();
        expect(auditEvents('payment_method.toggled'))->toHaveCount(2)->and(auditEvents('payment_method.toggled')[0]->data)->toBe(['is_active' => false]);
    });

    it('refuses to deactivate the cash method', function () {
        $cash = adminCash();
        $this->actingAs($this->owner)->from('/admin/payment-methods')->post("/admin/payment-methods/{$cash->id}/toggle")
            ->assertSessionHasErrors(['form' => 'Metode tunai selalu aktif dan tidak bisa dinonaktifkan.']);
        expect($cash->fresh()->is_active)->toBeTrue()->and(auditEvents('payment_method.toggled'))->toHaveCount(0);

        expect(fn () => DB::table('payment_methods')->where('id', $cash->id)->update(['is_active' => false]))->toThrow(QueryException::class);
    });
});

describe('FT-ADMIN-01 (units)', function () {
    it('lists units with how many products use each, to the owner only', function () {
        Product::factory()->count(2)->create();
        $this->actingAs($this->owner)->get('/admin/units')->assertInertia(fn ($p) => $p
            ->component('admin/units')->where('units.0.code', 'pcs')->where('units.0.products', 2)->where('units.8.code', 'm')->where('units.8.allowsDecimal', true));
        $this->actingAs($this->admin)->get('/admin/units')->assertForbidden();
        $this->actingAs($this->cashier)->post('/admin/units', ['code' => 'x', 'name' => 'X', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
    });

    it('adds a unit once per client_uuid with an audit entry', function () {
        $key = (string) Str::uuid();
        $body = ['code' => 'kg', 'name' => 'Kilogram', 'allows_decimal' => true, 'client_uuid' => $key];
        $this->actingAs($this->owner)->post('/admin/units', $body)->assertSessionHasNoErrors();
        $this->post('/admin/units', $body)->assertSessionHasNoErrors();

        expect(Unit::query()->where('code', 'kg')->get())->toHaveCount(1)->and(Unit::query()->where('code', 'kg')->value('allows_decimal'))->toBeTrue();
        expect(auditEvents('unit.created'))->toHaveCount(1);
        $this->postJson('/admin/units', ['code' => 'gr', 'name' => 'Gram', 'client_uuid' => $key])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
    });

    it('validates the code and name, unique ignoring case', function () {
        $this->actingAs($this->owner)->from('/admin/units');
        $this->post('/admin/units', ['code' => 'PCS', 'name' => 'Lain', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors(['code' => 'Kode satuan sudah dipakai.']);
        $this->post('/admin/units', ['code' => 'sebelas1234', 'name' => 'Terlalu', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('code');
        $this->post('/admin/units', ['code' => 'a b', 'name' => 'Spasi', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('code');
        $this->post('/admin/units', ['code' => '', 'name' => '', 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors(['code', 'name']);
        $this->post('/admin/units', ['code' => 'x', 'name' => str_repeat('n', 31), 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('name');
        expect(Unit::query()->count())->toBe(9);
    });

    it('renames a unit under the loaded version and bumps the catalog when the code changes', function () {
        $rim = Unit::query()->where('code', 'rim')->firstOrFail();
        $catalog = CatalogVersion::current();
        $this->actingAs($this->owner)->put("/admin/units/{$rim->id}", ['code' => 'rim', 'name' => 'Rim kertas', 'version' => 1])->assertSessionHasNoErrors();
        expect($rim->fresh())->name->toBe('Rim kertas')->version->toBe(2)->and(CatalogVersion::current())->toBe($catalog);

        $this->put("/admin/units/{$rim->id}", ['code' => 'rm', 'name' => 'Rim kertas', 'version' => 2])->assertSessionHasNoErrors();
        expect(CatalogVersion::current())->toBe($catalog + 1)->and(auditEvents('unit.updated'))->toHaveCount(2);

        $this->putJson("/admin/units/{$rim->id}", ['code' => 'rm', 'name' => 'Lama', 'version' => 1])->assertStatus(409)->assertJsonPath('error.code', 'STALE_VERSION');
        $this->from('/x')->put("/admin/units/{$rim->id}", ['code' => 'PCS', 'name' => 'Rim', 'version' => 3])->assertSessionHasErrors(['code' => 'Kode satuan sudah dipakai.']);
    });

    it('changes the decimals flag only while no product uses the unit', function () {
        $pak = Unit::query()->where('code', 'pak')->firstOrFail();
        $this->actingAs($this->owner)->put("/admin/units/{$pak->id}", ['code' => 'pak', 'name' => 'Pak', 'allows_decimal' => true, 'version' => 1])->assertSessionHasNoErrors();
        expect($pak->fresh()->allows_decimal)->toBeTrue();
        expect(auditEvents('unit.updated')[0]->data['allows_decimal'])->toBe([false, true]);

        Product::factory()->create(['unit_id' => $pak->id]);
        $this->from('/admin/units')->put("/admin/units/{$pak->id}", ['code' => 'pak', 'name' => 'Pak', 'allows_decimal' => false, 'version' => 2])
            ->assertSessionHasErrors(['allows_decimal' => 'Satuan ini dipakai 1 produk, jadi pilihan desimalnya tidak bisa diubah.']);
        expect($pak->fresh())->allows_decimal->toBeTrue()->version->toBe(2);

        // Renaming a used unit keeps its flag and is allowed.
        $this->put("/admin/units/{$pak->id}", ['code' => 'pak', 'name' => 'Pak isi', 'allows_decimal' => true, 'version' => 2])->assertSessionHasNoErrors();
        expect($pak->fresh()->name)->toBe('Pak isi');
    });

    it('rechecks the decimals flag inside the product transaction', function () {
        // The form validated against a decimal unit that became whole before the write: the writer refuses.
        $pcs = Unit::query()->where('code', 'pcs')->firstOrFail();
        expect(fn () => ProductWriter::create($this->owner, productPayload(['unit_id' => $pcs->id, 'min_stock_milli' => 1500, 'category_id' => null, 'photo_sha256' => null, 'remove_photo' => false])))
            ->toThrow(ValidationException::class, 'Satuan ini tidak memakai desimal.');
        expect(Product::query()->count())->toBe(0);
    });
});
