<?php

use App\Models\PemilihFamily;
use App\Models\PemilihRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('denies automatic family management for a UDM account with a scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    foreach (['UDM 1', 'UDM 2'] as $udm) {
        foreach (['AHMAD BIN ALI', 'SITI BINTI OMAR'] as $name) {
            createKeluargaPemilihRecord(['name' => $name, 'dm' => $udm, 'no_rumah' => '12', 'address' => 'Jalan Ujian']);
        }
    }

    $this->actingAs($user)->postJson(route('keluarga-pemilih.auto'))->assertForbidden();
    $this->postJson(route('keluarga-pemilih.auto-father'))->assertForbidden();
    $this->postJson(route('keluarga-pemilih.auto'), ['udm' => 'UDM 2'])->assertForbidden();
    $this->assertDatabaseCount('pemilih_families', 0);
    $this->assertDatabaseCount('pemilih_family_members', 0);
});

it('denies automatic family management for a UDM account without a scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => null,
    ]);
    $this->actingAs($user)->postJson(route('keluarga-pemilih.auto'))->assertForbidden();
    $this->postJson(route('keluarga-pemilih.auto-father'))->assertForbidden();
});

it('saves multiple normalized hashtags and filters reviewed families and exports within scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    $family = PemilihFamily::query()->create(['name' => 'Berhashtag', 'reviewed_at' => now(), 'remark' => 'Nota lama']);
    $family->members()->attach(createKeluargaPemilihRecord());
    $other = PemilihFamily::query()->create(['name' => 'Lain', 'reviewed_at' => now(), 'hashtags' => ['lain']]);
    $other->members()->attach(createKeluargaPemilihRecord());
    $outside = PemilihFamily::query()->create(['name' => 'Luar skop', 'reviewed_at' => now(), 'hashtags' => ['rahsia']]);
    $outside->members()->attach(createKeluargaPemilihRecord(['dm' => 'UDM 2']));

    $this->actingAs($user)->put(route('keluarga-pemilih.hashtags.update', $family), [
        'hashtags' => ['#Bantuan', 'susulan', 'bantuan'], 'tab' => 'reviewed', 'udm' => 'UDM 1',
    ])->assertRedirect();
    expect($family->fresh()->hashtags)->toBe(['bantuan', 'susulan']);
    expect($family->fresh()->remark)->toBe('Nota lama');
    $params = ['tab' => 'reviewed', 'udm' => 'UDM 1', 'hashtag' => 'bantuan'];
    $this->get(route('keluarga-pemilih.index', $params))->assertInertia(fn ($page) => $page
        ->has('families.data', 1)->where('families.data.0.id', $family->id)
        ->where('families.data.0.hashtags', ['bantuan', 'susulan'])
        ->where('availableHashtags', ['bantuan', 'lain', 'susulan'])
        ->where('filters.hashtag', 'bantuan'));
    $this->getJson(route('keluarga-pemilih.index', [...$params, 'export' => 1]))
        ->assertJsonCount(1, 'families')->assertJsonPath('families.0.id', $family->id);
    $this->putJson(route('keluarga-pemilih.hashtags.update', $outside), ['hashtags' => ['ujian']])->assertNotFound();
    $this->putJson(route('keluarga-pemilih.hashtags.update', $family), ['hashtags' => ['tidak sah']])->assertUnprocessable();
    $this->put(route('keluarga-pemilih.hashtags.update', $family), ['hashtags' => []])->assertRedirect();
    expect($family->fresh()->hashtags)->toBe([]);
    $family->update(['reviewed_at' => null]);
    $this->putJson(route('keluarga-pemilih.hashtags.update', $family), ['hashtags' => ['ujian']])->assertNotFound();
});

function createKeluargaPemilihRecord(array $attributes = []): PemilihRecord
{
    return PemilihRecord::query()->create(array_merge([
        'identity_number' => (string) Str::uuid(),
        'name' => 'Pemilih Ujian',
        'no_kp' => (string) random_int(100000000000, 999999999999),
        'dm' => 'UDM 1',
        'locality' => 'LOKALITI A',
        'race' => 'MELAYU',
        'status' => 'aktif',
        'is_manual' => false,
    ], $attributes));
}

it('exports all reviewed families within the selected scope without pagination', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    for ($i = 0; $i < 14; $i++) {
        $voter = createKeluargaPemilihRecord(['phone_mobile' => '01112345678', 'catatan' => 'Nota eksport']);
        $family = PemilihFamily::query()->create(['name' => "Keluarga $i", 'reviewed_at' => now(), 'remark' => 'Nota keluarga']);
        $family->members()->attach($voter);
    }
    foreach ([['UDM 2', now()], ['UDM 1', null]] as [$udm, $reviewedAt]) {
        $voter = createKeluargaPemilihRecord(['dm' => $udm]);
        $family = PemilihFamily::query()->create(['name' => 'Dikecualikan', 'reviewed_at' => $reviewedAt]);
        $family->members()->attach($voter);
    }
    $this->actingAs($user)->getJson(route('keluarga-pemilih.index', [
        'tab' => 'reviewed', 'udm' => 'UDM 2', 'export' => 1,
    ]))->assertOk()->assertJsonCount(14, 'families')
        ->assertJsonPath('families.0.remark', 'Nota keluarga')
        ->assertJsonPath('families.0.members.0.dm', 'UDM 1')
        ->assertJsonPath('families.0.members.0.phone_mobile', '01112345678')
        ->assertJsonPath('families.0.members.0.catatan', 'Nota eksport');
});

it('exports unreviewed families without pagination and excludes reviewed families', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    for ($i = 0; $i < 14; $i++) {
        $family = PemilihFamily::query()->create(['name' => "Keluarga $i", 'remark' => 'Tidak dieksport']);
        $family->members()->attach(createKeluargaPemilihRecord());
    }
    $reviewed = PemilihFamily::query()->create(['name' => 'Disemak', 'reviewed_at' => now()]);
    $reviewed->members()->attach(createKeluargaPemilihRecord());
    $other = PemilihFamily::query()->create(['name' => 'Luar skop']);
    $other->members()->attach(createKeluargaPemilihRecord(['dm' => 'UDM 2']));

    $this->actingAs($user)->getJson(route('keluarga-pemilih.index', [
        'tab' => 'families', 'udm' => 'UDM 2', 'export' => 1,
    ]))->assertOk()->assertJsonCount(14, 'families')
        ->assertJsonPath('families.0.remark', null)
        ->assertJsonPath('families.0.members.0.dm', 'UDM 1');
});

it('exports all filtered unassigned voters within the user scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    for ($i = 0; $i < 22; $i++) {
        createKeluargaPemilihRecord(['name' => "AHMAD $i", 'cula_code' => '1']);
    }
    foreach ([
        ['dm' => 'UDM 2'], ['locality' => 'LOKALITI B'], ['cula_code' => '2'],
        ['cula_code' => '8'], ['name' => 'TIDAK SEPADAN'],
    ] as $attributes) {
        createKeluargaPemilihRecord(array_merge(['name' => 'AHMAD', 'cula_code' => '1'], $attributes));
    }
    $family = PemilihFamily::query()->create(['name' => 'Sudah berkeluarga']);
    $family->members()->attach(createKeluargaPemilihRecord(['name' => 'AHMAD', 'cula_code' => '1']));
    $this->actingAs($user)->getJson(route('keluarga-pemilih.index', [
        'tab' => 'unassigned', 'udm' => 'UDM 2', 'locality' => 'LOKALITI A',
        'q' => 'AHMAD', 'cula_codes' => ['1'], 'export' => 1,
    ]))->assertOk()->assertJsonCount(22, 'families')
        ->assertJsonPath('families.0.members.0.dm', 'UDM 1');
});

it('filters list and export by phone availability and uncoded status on every tab', function (string $tab) {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $matches = [];
    foreach ([
        ['phone_mobile' => '01112345678', 'cula_code' => null],
        ['phone_home' => '049876543', 'cula_code' => '?'],
        ['phone_mobile' => '   ', 'phone_home' => '', 'cula_code' => null],
        ['phone_mobile' => '01199999999', 'cula_code' => '1'],
    ] as $index => $attributes) {
        $voter = createKeluargaPemilihRecord($attributes);
        if ($index < 2) {
            $matches[] = $voter->id;
        }
        if ($tab !== 'unassigned') {
            $family = PemilihFamily::query()->create([
                'name' => "Keluarga $index",
                'reviewed_at' => $tab === 'reviewed' ? now() : null,
            ]);
            $family->members()->attach($voter);
            // Non-matching members must not leak into the filtered export.
            $family->members()->attach(createKeluargaPemilihRecord(['phone_mobile' => '', 'phone_home' => '', 'cula_code' => '1']));
        }
    }
    $params = ['tab' => $tab, 'udm' => 'UDM 1', 'has_phone' => 1, 'uncoded' => 1];
    $this->actingAs($user)->get(route('keluarga-pemilih.index', $params))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('filters.has_phone', true)
        ->where('filters.uncoded', true)
        ->where($tab === 'unassigned' ? 'unassignedVoters.total' : 'families.total', 2));
    $response = $this->getJson(route('keluarga-pemilih.index', [...$params, 'export' => 1]))
        ->assertOk()->assertJsonCount(2, 'families');
    expect(collect($response->json('families'))->pluck('members')->flatten(1)->pluck('id')->sort()->values()->all())
        ->toBe(collect($matches)->sort()->values()->all());
})->with(['families', 'reviewed', 'unassigned']);

it('creates a voter family manually, adds members, and removes a member', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $first = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI']);
    $second = createKeluargaPemilihRecord(['name' => 'SITI BINTI ALI', 'gender' => 'P', 'catatan' => 'Catatan ujian']);
    $third = createKeluargaPemilihRecord(['name' => 'AMIR BIN ALI']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ali',
            'pemilih_ids' => [$first->id, $second->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->assertDatabaseCount('pemilih_family_members', 2);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.members.store', $familyId), [
            'pemilih_ids' => [$third->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->assertDatabaseCount('pemilih_family_members', 3);

    $this->actingAs($user)
        ->deleteJson(route('keluarga-pemilih.members.destroy', [$familyId, $third->id]))
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('removed_member_ids.0', $third->id)
        ->assertJsonPath('removed_active_count', 1)
        ->assertJsonPath('member_count', 2)
        ->assertJsonPath('family_deleted', false);

    $this->assertDatabaseMissing('pemilih_family_members', [
        'pemilih_family_id' => $familyId,
        'pemilih_record_id' => $third->id,
    ]);

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('KeluargaPemilih/Index')
            ->where('families.data.0.name', 'Keluarga Ali')
            ->where('families.data.0.member_count', 2)
            ->where('families.data.0.members.1.gender', 'P')
            ->where('families.data.0.members.1.catatan', 'Catatan ujian')
            ->where('stats.assigned', 2)
            ->where('stats.unassigned', 1));
});

it('returns the affected family for management without leaving unassigned voters', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $first = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI']);
    $second = createKeluargaPemilihRecord(['name' => 'SITI BINTI ALI']);
    $filters = ['udm' => 'UDM 1', 'q' => 'AHMAD', 'tab' => 'unassigned'];

    $this->actingAs($user)->post(route('keluarga-pemilih.store'), [
        ...$filters, 'pemilih_ids' => [$first->id],
    ])->assertSessionHas('managed_family_id');
    $family = PemilihFamily::query()->sole();

    $this->get(route('keluarga-pemilih.index', $filters))->assertInertia(fn ($page) => $page
        ->where('filters.tab', 'unassigned')
        ->where('filters.q', 'AHMAD')
        ->where('managedFamily.id', $family->id)
        ->where('managedFamily.member_count', 1));

    $this->post(route('keluarga-pemilih.members.store', $family), [
        ...$filters, 'pemilih_ids' => [$second->id],
    ])->assertSessionHas('managed_family_id', $family->id);
    $this->get(route('keluarga-pemilih.index', $filters))->assertInertia(fn ($page) => $page
        ->where('managedFamily.member_count', 2));

    $this->put(route('keluarga-pemilih.address.update', $family), [
        ...$filters, 'manage_family' => $family->id, 'address' => 'Alamat ujian',
    ])->assertRedirect(route('keluarga-pemilih.index', [...$filters, 'manage_family' => $family->id]));
    $this->get(route('keluarga-pemilih.index', [...$filters, 'manage_family' => $family->id]))
        ->assertInertia(fn ($page) => $page->where('managedFamily.address', 'Alamat ujian'));

    $this->put(route('keluarga-pemilih.review', $family), [
        ...$filters, 'manage_family' => $family->id, 'reviewed' => true,
    ])->assertRedirect(route('keluarga-pemilih.index', [...$filters, 'manage_family' => $family->id]));
});

it('does not expose a managed family outside the user scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create(['access_level' => 'udm', 'scope_key' => 'UDM 1']);
    $voter = createKeluargaPemilihRecord(['dm' => 'UDM 2']);
    $family = PemilihFamily::query()->create(['name' => 'Keluarga luar', 'created_by' => $user->id]);
    $family->members()->attach($voter->id, ['created_by' => $user->id]);

    $this->actingAs($user)->get(route('keluarga-pemilih.index', ['manage_family' => $family->id]))
        ->assertInertia(fn ($page) => $page->where('managedFamily', null));
});

it('saves, displays and clears a family address within the user scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm',
        'scope_key' => 'UDM 1',
    ]);
    $voter = createKeluargaPemilihRecord();
    $family = PemilihFamily::query()->create(['name' => 'Keluarga Ujian', 'created_by' => $user->id]);
    $family->members()->attach($voter->id);

    $this->actingAs($user)->put(route('keluarga-pemilih.address.update', $family), [
        'address' => "  No. 12, Jalan Baru\n08200 Sik, Kedah  ",
    ])->assertRedirect();
    expect($family->fresh()->address)->toBe("No. 12, Jalan Baru\n08200 Sik, Kedah");
    $this->get(route('keluarga-pemilih.index'))->assertInertia(fn ($page) => $page
        ->where('families.data.0.address', "No. 12, Jalan Baru\n08200 Sik, Kedah"));

    $this->put(route('keluarga-pemilih.address.update', $family), ['address' => str_repeat('a', 2001)])
        ->assertSessionHasErrors('address');
    $this->put(route('keluarga-pemilih.address.update', $family), ['address' => ''])->assertRedirect();
    expect($family->fresh()->address)->toBeNull();

    $outside = PemilihFamily::query()->create(['name' => 'Keluarga Luar', 'address' => 'Alamat asal']);
    $outside->members()->attach(createKeluargaPemilihRecord(['dm' => 'UDM 2'])->id);
    $this->put(route('keluarga-pemilih.address.update', $outside), ['address' => 'Alamat baharu'])->assertNotFound();
    expect($outside->fresh()->address)->toBe('Alamat asal');
});

it('defaults the family address to the most common nonempty member address', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $family = PemilihFamily::query()->create(['name' => 'Keluarga Majoriti']);
    foreach ([
        ['alamat_kediaman' => 'Jalan Baru', 'address' => 'Alamat Lama'],
        ['address' => '  jalan   baru  '],
        ['alamat_kp' => 'Jalan Lain'],
        [], [], [],
    ] as $attributes) {
        $family->members()->attach(createKeluargaPemilihRecord($attributes)->id);
    }

    $this->actingAs($user)->get(route('keluarga-pemilih.index'))
        ->assertInertia(fn ($page) => $page
            ->where('families.data.0.address', fn ($address) => in_array($address, ['Jalan Baru', 'jalan   baru'], true)));
});

it('randomly selects only among the most common addresses when tied', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $family = PemilihFamily::query()->create(['name' => 'Keluarga Seri']);
    foreach (['Alamat A', 'Alamat A', 'Alamat B', 'Alamat B', 'Alamat C'] as $address) {
        $family->members()->attach(createKeluargaPemilihRecord(['address' => $address])->id);
    }

    $this->actingAs($user)->get(route('keluarga-pemilih.index'))
        ->assertInertia(fn ($page) => $page
            ->where('families.data.0.address', fn ($address) => in_array($address, ['Alamat A', 'Alamat B'], true)));
});

it('lists existing families for the picker within the user scope and includes reviewed families', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm', 'scope_key' => 'UDM 1',
    ]);
    foreach (['UDM 1', 'UDM 2'] as $udm) {
        $voter = createKeluargaPemilihRecord(['dm' => $udm]);
        $family = PemilihFamily::query()->create([
            'name' => 'Keluarga Ali '.$udm, 'created_by' => $user->id, 'reviewed_at' => now(),
        ]);
        $family->members()->attach($voter->id, ['created_by' => $user->id]);
    }

    $this->actingAs($user)->getJson(route('keluarga-pemilih.families.search', ['q' => 'Ali']))
        ->assertOk()->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.name', 'Keluarga Ali UDM 1')
        ->assertJsonPath('data.0.members_count', 1);
    $this->getJson(route('keluarga-pemilih.families.search', ['udm' => 'UDM 2']))
        ->assertOk()->assertJsonPath('total', 0);
    $this->getJson(route('keluarga-pemilih.families.search', ['q' => 'Tiada']))
        ->assertOk()->assertJsonPath('total', 0);
});

it('shows only Malay voters in family lists, unassigned lists, and voter search', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $malayFamilyMember = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI', 'race' => 'MELAYU']);
    $nonMalayFamilyMember = createKeluargaPemilihRecord(['name' => 'CHEN WEI', 'race' => 'CINA']);
    $nonMalayOnlyFamilyMember = createKeluargaPemilihRecord(['name' => 'RAJ KUMAR', 'race' => 'INDIA']);
    $malayUnassigned = createKeluargaPemilihRecord(['name' => 'SITI BINTI ALI', 'race' => 'M']);
    $nonMalayUnassigned = createKeluargaPemilihRecord(['name' => 'LEE MEI', 'race' => 'CINA']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ali',
            'pemilih_ids' => [$malayFamilyMember->id, $nonMalayFamilyMember->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Kumar',
            'pemilih_ids' => [$nonMalayOnlyFamilyMember->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('families.total', 1)
            ->where('families.data.0.name', 'Keluarga Ali')
            ->where('families.data.0.member_count', 1)
            ->where('families.data.0.members.0.id', $malayFamilyMember->id)
            ->where('stats.voters', 2)
            ->where('stats.assigned', 1)
            ->where('stats.unassigned', 1));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => 'unassigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unassignedVoters.total', 1)
            ->where('unassignedVoters.data.0.id', $malayUnassigned->id));

    $this->actingAs($user)
        ->getJson(route('keluarga-pemilih.search', ['q' => 'LEE MEI']))
        ->assertOk()
        ->assertJsonCount(0, 'voters');
});

it('auto-groups only voters with exact house, address, locality, and UDM matches', function () {
    $user = User::factory()->masterAdmin()->create();

    foreach (['AHMAD BIN ALI', 'SITI BINTI ALI', 'AMIR BIN ALI'] as $name) {
        createKeluargaPemilihRecord([
            'name' => $name,
            'no_rumah' => '12A',
            'alamat_kediaman' => 'NO 12A, JALAN MAWAR',
        ]);
    }

    $sameHouseDifferentAddress = createKeluargaPemilihRecord([
        'name' => 'RANI BINTI ABU',
        'no_rumah' => '12A',
        'alamat_kediaman' => 'NO 12A, JALAN MELUR',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'RAHIM BIN ABU',
        'no_rumah' => '99',
        'alamat_kediaman' => 'NO 99, JALAN MELUR',
    ]);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.auto'))
        ->assertRedirect(route('keluarga-pemilih.index'))
        ->assertSessionHas('success', 'Auto selesai: 1 keluarga berpadanan kuat dibentuk, melibatkan 3 pemilih.');

    $this->assertDatabaseCount('pemilih_families', 1);
    $this->assertDatabaseCount('pemilih_family_members', 3);
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_record_id' => $sameHouseDifferentAddress->id]);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.auto'))
        ->assertSessionHas('success', 'Tiada kumpulan yang cukup padanan kuat untuk dijadikan keluarga secara automatik.');

    $this->assertDatabaseCount('pemilih_families', 1);
});

it('auto-groups only unassigned voters and leaves existing family data untouched', function () {
    $user = User::factory()->masterAdmin()->create();

    $existingMembers = [
        createKeluargaPemilihRecord([
            'name' => 'AHMAD BIN ALI',
            'no_rumah' => '8',
            'alamat_kediaman' => 'NO 8, JALAN MAWAR',
        ]),
        createKeluargaPemilihRecord([
            'name' => 'SITI BINTI ALI',
            'no_rumah' => '8',
            'alamat_kediaman' => 'NO 8, JALAN MAWAR',
        ]),
    ];
    $alreadyGroupedButUnassignedMatch = createKeluargaPemilihRecord([
        'name' => 'RANI BINTI ALI',
        'no_rumah' => '8',
        'alamat_kediaman' => 'NO 8, JALAN MAWAR',
    ]);
    $newAutoMembers = [
        createKeluargaPemilihRecord([
            'name' => 'HASSAN BIN SALLEH',
            'no_rumah' => '22',
            'alamat_kediaman' => 'NO 22, JALAN MELUR',
        ]),
        createKeluargaPemilihRecord([
            'name' => 'FARAH BINTI SALLEH',
            'no_rumah' => '22',
            'alamat_kediaman' => 'NO 22, JALAN MELUR',
        ]),
    ];

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Sedia Ada',
            'pemilih_ids' => collect($existingMembers)->pluck('id')->all(),
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $existingFamilyId = DB::table('pemilih_families')->where('name', 'Keluarga Sedia Ada')->value('id');

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.auto'))
        ->assertRedirect(route('keluarga-pemilih.index'))
        ->assertSessionHas('success', 'Auto selesai: 1 keluarga berpadanan kuat dibentuk, melibatkan 2 pemilih.');

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $existingFamilyId,
        'name' => 'Keluarga Sedia Ada',
    ]);
    expect(DB::table('pemilih_family_members')->where('pemilih_family_id', $existingFamilyId)->pluck('pemilih_record_id')->sort()->values()->all())
        ->toBe(collect($existingMembers)->pluck('id')->sort()->values()->all());
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_record_id' => $alreadyGroupedButUnassignedMatch->id]);
    foreach ($newAutoMembers as $member) {
        $this->assertDatabaseHas('pemilih_family_members', ['pemilih_record_id' => $member->id]);
    }
    $this->assertDatabaseCount('pemilih_families', 2);
    $this->assertDatabaseCount('family_creation_movements', 2);
});

it('restricts auto family and auto father actions to master administrators', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();

    $this->actingAs($user)
        ->postJson(route('keluarga-pemilih.auto'))
        ->assertForbidden();

    $this->actingAs($user)
        ->postJson(route('keluarga-pemilih.auto-father'))
        ->assertForbidden();
});

it('auto-marks the only man in a couple and runs the father auto-add flow', function () {
    $user = User::factory()->masterAdmin()->create();
    $father = createKeluargaPemilihRecord(['name' => 'ISMAIL BIN AHMAD', 'gender' => 'L']);
    $mother = createKeluargaPemilihRecord(['name' => 'NURAINI BINTI RAHMAN', 'gender' => 'P']);
    $child = createKeluargaPemilihRecord(['name' => 'NURUL BT ISMAIL', 'gender' => 'P']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ismail',
            'pemilih_ids' => [$father->id, $mother->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->post(route('keluarga-pemilih.auto-father'))
        ->assertRedirect(route('keluarga-pemilih.index'))
        ->assertSessionHas('success', 'Auto Add Ayah selesai: ayah ditandakan dalam 1 keluarga, 1 pemilih ditambah secara automatik.');

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'father_pemilih_record_id' => $father->id,
    ]);
    $this->assertDatabaseHas('pemilih_family_members', [
        'pemilih_family_id' => $familyId,
        'pemilih_record_id' => $child->id,
        'auto_added_by_father_id' => $father->id,
    ]);
});

it('auto-marks the unique man whose name matches the repeated bin or binti anchor', function () {
    $user = User::factory()->masterAdmin()->create();
    $father = createKeluargaPemilihRecord(['name' => 'AHMAD BIN SALLEH', 'gender' => 'L']);
    $mother = createKeluargaPemilihRecord(['name' => 'NURAINI BINTI RAHMAN', 'gender' => 'P']);
    $son = createKeluargaPemilihRecord(['name' => 'ALI BIN AHMAD', 'gender' => 'L']);
    $daughter = createKeluargaPemilihRecord(['name' => 'SITI BINTI AHMAD', 'gender' => 'P']);
    $unassignedChild = createKeluargaPemilihRecord(['name' => 'RANI BINTI AHMAD', 'gender' => 'P']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ahmad',
            'pemilih_ids' => [$father->id, $mother->id, $son->id, $daughter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->post(route('keluarga-pemilih.auto-father'))
        ->assertRedirect(route('keluarga-pemilih.index'))
        ->assertSessionHas('success', 'Auto Add Ayah selesai: ayah ditandakan dalam 1 keluarga, 1 pemilih ditambah secara automatik.');

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'father_pemilih_record_id' => $father->id,
    ]);
    $this->assertDatabaseHas('pemilih_family_members', [
        'pemilih_family_id' => $familyId,
        'pemilih_record_id' => $unassignedChild->id,
        'auto_added_by_father_id' => $father->id,
    ]);
});

it('confirms a family without redirecting JSON requests and supports cancelling review', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $voter = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI', 'alamat_kediaman' => '122 PEKAN BATU LIMA']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ali',
            'pemilih_ids' => [$voter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.review', $familyId), [
            'reviewed' => true,
            'udm' => 'UDM 1',
            'tab' => 'families',
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Keluarga berjaya disahkan.');

    $remarkUrl = route('keluarga-pemilih.remark.update', $familyId);
    $this->put($remarkUrl, ['remark' => 'Semak alamat', 'tab' => 'reviewed', 'udm' => 'UDM 1'])
        ->assertRedirect(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => 'reviewed']));

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'reviewed_by' => $user->id,
        'address' => '122 PEKAN BATU LIMA',
    ]);
    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('families.total', 0)
            ->where('familyTabCounts.families', 0)
            ->where('familyTabCounts.reviewed', 1));
    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => 'reviewed']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.tab', 'reviewed')
            ->where('families.total', 1)
            ->where('familyTabCounts.families', 0)
            ->where('familyTabCounts.reviewed', 1)
            ->where('families.data.0.remark', 'Semak alamat')
            ->where('families.data.0.reviewed_by', $user->id));

    $this->put($remarkUrl, ['remark' => ''])->assertRedirect();
    $this->assertDatabaseHas('pemilih_families', ['id' => $familyId, 'remark' => null]);

    $this->actingAs($user)
        ->put(route('keluarga-pemilih.review', $familyId), [
            'reviewed' => false,
            'udm' => 'UDM 1',
            'tab' => 'reviewed',
        ])
        ->assertRedirect(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => 'families']));

    $this->put($remarkUrl, ['remark' => 'Ujian'])->assertNotFound();

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'reviewed_at' => null,
        'reviewed_by' => null,
    ]);
});

it('supports non-adjacent name tokens and ranks family results by the closest match', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $closest = createKeluargaPemilihRecord(['name' => 'ABDUL AHMAD']);
    $nearMatch = createKeluargaPemilihRecord(['name' => 'ABDUL KHALID BIN AHMAD']);
    $searchExact = createKeluargaPemilihRecord(['name' => 'ABDUL AHMAD']);
    $searchNearMatch = createKeluargaPemilihRecord(['name' => 'ABDUL KHALID BIN AHMAD']);
    $unmatched = createKeluargaPemilihRecord(['name' => 'ABDUL KHALID BIN SALLEH']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdul Khalid',
            'pemilih_ids' => [$nearMatch->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdul Ahmad',
            'pemilih_ids' => [$closest->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'q' => 'abdul ahmad']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('families.data.0.name', 'Keluarga Abdul Ahmad')
            ->where('families.data.1.name', 'Keluarga Abdul Khalid'));

    $this->actingAs($user)
        ->getJson(route('keluarga-pemilih.search', ['q' => 'abdul ahmad']))
        ->assertOk()
        ->assertJsonCount(2, 'voters')
        ->assertJsonPath('voters.0.id', $searchExact->id)
        ->assertJsonPath('voters.1.id', $searchNearMatch->id);
});

it('sorts manual suggestions by strong address and bin, binti, or bt matches', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $anchor = createKeluargaPemilihRecord([
        'name' => 'AHMAD BIN HASHIM',
        'no_rumah' => '12A',
        'alamat_kediaman' => 'NO 12A, JALAN MAWAR',
    ]);
    $sameParent = createKeluargaPemilihRecord([
        'name' => 'SITI BINTI HASHIM',
        'no_rumah' => '20',
        'alamat_kediaman' => 'NO 20, JALAN MAWAR',
    ]);
    $sameParentBt = createKeluargaPemilihRecord([
        'name' => 'RANI BT HASHIM',
        'no_rumah' => '21',
        'alamat_kediaman' => 'NO 21, JALAN MAWAR',
    ]);
    $sameHouseAndAddress = createKeluargaPemilihRecord([
        'name' => 'AMIR BIN ABU',
        'no_rumah' => '12A',
        'alamat_kediaman' => 'NO 12A, JALAN MAWAR',
        'avatar' => 'avatars/amir.jpg',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'RANI BINTI ABU',
        'no_rumah' => '99',
        'alamat_kediaman' => 'NO 99, JALAN MAWAR',
    ]);

    $this->actingAs($user)
        ->getJson(route('keluarga-pemilih.search', ['anchor_id' => $anchor->id]))
        ->assertOk()
        ->assertJsonPath('voters.0.id', $sameHouseAndAddress->id)
        ->assertJsonPath('voters.0.avatar_url', route('pemilih.avatar', [
            'pemilihRecord' => $sameHouseAndAddress->id,
            't' => $sameHouseAndAddress->updated_at->timestamp,
        ]))
        ->assertJsonPath('voters.0.match_score', 100)
        ->assertJsonPath('voters.1.id', $sameParentBt->id)
        ->assertJsonPath('voters.1.match_reasons.0', 'Bin/Binti/BT sama')
        ->assertJsonPath('voters.2.id', $sameParent->id)
        ->assertJsonPath('voters.2.match_reasons.0', 'Bin/Binti/BT sama');
});

it('does not allow users to create a family outside their voter scope', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm',
        'scope_key' => 'UDM 1',
    ]);
    $outsideVoter = createKeluargaPemilihRecord(['dm' => 'UDM 2']);

    $this->actingAs($user)
        ->from(route('keluarga-pemilih.index'))
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Luar Skop',
            'pemilih_ids' => [$outsideVoter->id],
        ])
        ->assertSessionHasErrors('pemilih_ids');

    $this->assertDatabaseCount('pemilih_families', 0);
});

it('automatically selects the users UDM and ignores requests to switch outside that UDM', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create([
        'access_level' => 'udm',
        'scope_key' => 'UDM 2',
    ]);
    $inScopeVoter = createKeluargaPemilihRecord(['name' => 'RAHIM BIN ABU', 'dm' => 'UDM 2']);
    createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI', 'dm' => 'UDM 1']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga UDM 2',
            'pemilih_ids' => [$inScopeVoter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.udm', 'UDM 2')
            ->where('families.total', 1)
            ->where('families.data.0.name', 'Keluarga UDM 2')
            ->where('udmSummaries.0.udm', 'UDM 2'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.udm', 'UDM 2')
            ->where('families.total', 1)
            ->where('families.data.0.name', 'Keluarga UDM 2'));
});

it('shows UDM family and unassigned voter counts and filters the family list', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();

    $udmOneMembers = [
        createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI', 'dm' => 'UDM 1']),
        createKeluargaPemilihRecord(['name' => 'SITI BINTI ALI', 'dm' => 'UDM 1']),
    ];
    createKeluargaPemilihRecord(['name' => 'UNASSIGNED UDM 1', 'dm' => 'UDM 1']);

    $udmTwoMembers = [
        createKeluargaPemilihRecord(['name' => 'RAHIM BIN ABU', 'dm' => 'UDM 2']),
    ];
    $udmTwoUnassigned = createKeluargaPemilihRecord(['name' => 'UNASSIGNED UDM 2 A', 'dm' => 'UDM 2']);
    createKeluargaPemilihRecord(['name' => 'UNASSIGNED UDM 2 B', 'dm' => 'UDM 2', 'locality' => 'LOKALITI B']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga UDM 1',
            'pemilih_ids' => collect($udmOneMembers)->pluck('id')->all(),
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga UDM 2',
            'pemilih_ids' => collect($udmTwoMembers)->pluck('id')->all(),
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $udmTwoFamilyId = DB::table('pemilih_families')->where('name', 'Keluarga UDM 2')->value('id');
    $this->actingAs($user)
        ->post(route('keluarga-pemilih.members.store', $udmTwoFamilyId), [
            'pemilih_ids' => [$udmTwoUnassigned->id],
            'udm' => 'UDM 2',
            'locality' => 'LOKALITI A',
            'q' => 'UNASSIGNED UDM 2 A',
            'tab' => 'families',
            'page' => 2,
        ])
        ->assertRedirect(route('keluarga-pemilih.index', [
            'udm' => 'UDM 2',
            'locality' => 'LOKALITI A',
            'q' => 'UNASSIGNED UDM 2 A',
            'tab' => 'families',
            'page' => 2,
        ]));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.udm', '')
            ->where('stats.families', 2)
            ->where('familyTabCounts.families', 2)
            ->where('familyTabCounts.reviewed', 0)
            ->where('stats.voters', 6)
            ->where('stats.unassigned', 2)
            ->where('udmSummaries.0.udm', 'UDM 1')
            ->where('udmSummaries.0.families', 1)
            ->where('udmSummaries.0.unassigned', 1)
            ->where('udmSummaries.1.udm', 'UDM 2')
            ->where('udmSummaries.1.families', 1)
            ->where('udmSummaries.1.unassigned', 1));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 2']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.udm', 'UDM 2')
            ->where('stats.families', 1)
            ->where('stats.voters', 3)
            ->where('stats.assigned', 2)
            ->where('stats.unassigned', 1)
            ->where('allStats.families', 2)
            ->where('allStats.voters', 6)
            ->where('allStats.unassigned', 2)
            ->where('families.data.0.name', 'Keluarga UDM 2')
            ->where('families.total', 1));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 2', 'locality' => 'LOKALITI B']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.udm', 'UDM 2')
            ->where('filters.locality', 'LOKALITI B')
            ->where('stats.families', 0)
            ->where('stats.voters', 1)
            ->where('stats.unassigned', 1)
            ->where('families.total', 0));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 2', 'tab' => 'unassigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.tab', 'unassigned')
            ->where('unassignedVoters.total', 1)
            ->where('unassignedVoters.data.0.name', 'UNASSIGNED UDM 2 B'));
});

it('groups unassigned voters by shared bin, binti or bt parent name before ordering by IC number', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    createKeluargaPemilihRecord([
        'name' => 'ZULKIFLI BIN SALLEH',
        'no_kp' => '100000000001',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'NUR AINI BINTI SALLEH',
        'no_kp' => '100000000004',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'AMIR BT SALLEH',
        'no_kp' => '100000000003',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'SITI BINTI ABU',
        'no_kp' => '100000000002',
    ]);

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => 'unassigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unassignedVoters.total', 4)
            ->where('unassignedVoters.data.0.no_kp', '100000000002')
            ->where('unassignedVoters.data.0.parent_name', 'ABU')
            ->where('unassignedVoters.data.1.no_kp', '100000000001')
            ->where('unassignedVoters.data.1.parent_name', 'SALLEH')
            ->where('unassignedVoters.data.2.no_kp', '100000000003')
            ->where('unassignedVoters.data.2.parent_name', 'SALLEH')
            ->where('unassignedVoters.data.3.no_kp', '100000000004')
            ->where('unassignedVoters.data.3.parent_name', 'SALLEH'));
});

it('hides deceased members and deceased-only families in both family tabs', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    foreach (['families', 'reviewed'] as $tab) {
        $family = PemilihFamily::query()->create(['name' => 'Keluarga Campuran', 'reviewed_at' => $tab === 'reviewed' ? now() : null]);
        $living = createKeluargaPemilihRecord(['name' => 'AHLI HIDUP', 'cula_code' => null]);
        $dead = createKeluargaPemilihRecord(['name' => 'AHLI MATI', 'cula_code' => '8']);
        $family->members()->attach([$living->id, $dead->id]);
        $family->update(['father_id' => $dead->id]);
        $deadFamily = PemilihFamily::query()->create(['name' => 'Keluarga Mati', 'reviewed_at' => $family->reviewed_at]);
        $deadFamily->members()->attach(createKeluargaPemilihRecord(['cula_code' => '8'])->id);

        $this->actingAs($user)->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => $tab]))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('families.total', 1)
            ->where('families.data.0.member_count', 1)
            ->where('families.data.0.members.0.id', $living->id)
            ->where('families.data.0.father_id', null));
        $this->actingAs($user)->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'tab' => $tab, 'q' => 'AHLI MATI']))
            ->assertOk()->assertInertia(fn ($page) => $page->where('families.total', 0));
    }
});

it('excludes deceased voters from the unassigned tab even when searched or filtered', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    createKeluargaPemilihRecord(['name' => 'PEMILIH HIDUP', 'cula_code' => null]);
    createKeluargaPemilihRecord(['name' => 'PEMILIH MATI', 'cula_code' => '8', 'cula_display_label' => 'MATI']);

    foreach ([[], ['q' => 'PEMILIH MATI'], ['cula_codes' => ['8']]] as $filters) {
        $this->actingAs($user)
            ->get(route('keluarga-pemilih.index', array_merge([
                'udm' => 'UDM 1',
                'tab' => 'unassigned',
            ], $filters)))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('unassignedVoters.total', $filters === [] ? 1 : 0)
                ->where('unassignedVoters.data', fn ($voters) => collect($voters)->every(fn ($voter) => $voter['cula_code'] !== '8')));
    }
});

it('filters unassigned voters by cula code, including voters not yet assigned a code', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    createKeluargaPemilihRecord([
        'name' => 'PEMILIH PAS BELUM BERKELUARGA',
        'no_kp' => '100000000001',
        'cula_code' => '2',
        'cula_display_label' => 'PAS',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'PEMILIH UMNO BELUM BERKELUARGA',
        'no_kp' => '100000000002',
        'cula_code' => '1',
        'cula_display_label' => 'UMNO',
    ]);
    createKeluargaPemilihRecord([
        'name' => 'PEMILIH BELUM DICULA',
        'no_kp' => '100000000003',
        'cula_code' => '0',
        'cula_display_label' => 'BELUM DICULA',
    ]);

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', [
            'udm' => 'UDM 1',
            'tab' => 'unassigned',
            'cula_codes' => ['2', '1'],
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.cula_codes', ['2', '1'])
            ->where('unassignedVoters.total', 2)
            ->where('unassignedVoters.data.0.name', 'PEMILIH PAS BELUM BERKELUARGA')
            ->where('unassignedVoters.data.1.name', 'PEMILIH UMNO BELUM BERKELUARGA'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', [
            'udm' => 'UDM 1',
            'tab' => 'unassigned',
            'cula_codes' => ['2', 'belum_dicula'],
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.cula_codes', ['2', 'belum_dicula'])
            ->where('unassignedVoters.total', 2));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', [
            'udm' => 'UDM 1',
            'tab' => 'unassigned',
            'cula_code' => '2',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.cula_code', '2')
            ->where('unassignedVoters.total', 1)
            ->where('unassignedVoters.data.0.name', 'PEMILIH PAS BELUM BERKELUARGA'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', [
            'udm' => 'UDM 1',
            'tab' => 'unassigned',
            'cula_code' => 'belum_dicula',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.cula_code', 'belum_dicula')
            ->where('unassignedVoters.total', 1)
            ->where('unassignedVoters.data.0.name', 'PEMILIH BELUM DICULA'));
});

it('searches for a voter and returns the family that contains the match', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $matchedVoter = createKeluargaPemilihRecord([
        'name' => 'HASSAN BIN SALLEH',
        'no_kp' => '990101025555',
    ]);
    $familyMember = createKeluargaPemilihRecord(['name' => 'SITI BINTI SALLEH']);
    $otherVoter = createKeluargaPemilihRecord(['name' => 'RANI BINTI ABU']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Salleh',
            'pemilih_ids' => [$matchedVoter->id, $familyMember->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abu',
            'pemilih_ids' => [$otherVoter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', ['udm' => 'UDM 1', 'q' => '990101025555']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.q', '990101025555')
            ->where('families.total', 1)
            ->where('families.data.0.name', 'Keluarga Salleh')
            ->where('families.data.0.member_count', 2));
});

it('allows a family label to be renamed', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $voter = createKeluargaPemilihRecord(['name' => 'NURULSHAHIDA BINTI ABDUL HALIM']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Baharu',
            'pemilih_ids' => [$voter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $newName = 'Keluarga NURULSHAHIDA BINTI ABDUL HALIM';

    $context = [
        'udm' => 'UDM 1',
        'locality' => 'LOKALITI A',
        'q' => 'NURULSHAHIDA',
        'tab' => 'families',
        'page' => 2,
    ];

    $this->actingAs($user)
        ->put(route('keluarga-pemilih.update', $familyId), ['name' => $newName, ...$context])
        ->assertRedirect(route('keluarga-pemilih.index', $context))
        ->assertSessionHas('success', 'Nama keluarga berjaya dikemaskini.');

    $this->assertDatabaseHas('pemilih_families', ['id' => $familyId, 'name' => $newName]);
});

it('deletes the last family member without redirecting and clamps an out-of-range page on next visit', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $voter = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ali',
            'pemilih_ids' => [$voter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $context = [
        'udm' => 'UDM 1',
        'locality' => 'LOKALITI A',
        'q' => 'AHMAD',
        'tab' => 'families',
        'page' => 2,
    ];

    $this->actingAs($user)
        ->deleteJson(route('keluarga-pemilih.members.destroy', [$familyId, $voter->id]))
        ->assertOk()
        ->assertJsonPath('removed_member_ids.0', $voter->id)
        ->assertJsonPath('removed_active_count', 1)
        ->assertJsonPath('member_count', 0)
        ->assertJsonPath('family_deleted', true);

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index', $context))
        ->assertRedirect(route('keluarga-pemilih.index', [
            'udm' => 'UDM 1',
            'locality' => 'LOKALITI A',
            'q' => 'AHMAD',
            'tab' => 'families',
        ]));
});

it('marks a family father and flags only children with that fathers bin or binti name', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $father = createKeluargaPemilihRecord(['name' => 'ABDUL HALIM BIN MOHAMAD']);
    $mother = createKeluargaPemilihRecord(['name' => 'NORAINI BINTI RAHMAN']);
    $child = createKeluargaPemilihRecord(['name' => 'NURULSHAHIDA BINTI ABDUL HALIM']);
    $otherChild = createKeluargaPemilihRecord(['name' => 'FARAH BINTI MOHAMAD']);
    $differentLocalityChild = createKeluargaPemilihRecord([
        'name' => 'AISYAH BINTI ABDUL HALIM',
        'locality' => 'LOKALITI B',
    ]);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga NORAINI BINTI RAHMAN',
            'pemilih_ids' => [$mother->id, $father->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');

    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $father->id])
        ->assertOk()
        ->assertJsonPath('father_id', $father->id)
        ->assertJsonPath('father_name', 'ABDUL HALIM BIN MOHAMAD')
        ->assertJsonPath('family_name', 'Keluarga ABDUL HALIM BIN MOHAMAD')
        ->assertJsonPath('added_count', 1)
        ->assertJsonPath('added_members.0.id', $child->id)
        ->assertJsonPath('member_count', 3);

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'father_pemilih_record_id' => $father->id,
        'name' => 'Keluarga ABDUL HALIM BIN MOHAMAD',
    ]);
    $this->assertDatabaseHas('pemilih_family_members', [
        'pemilih_family_id' => $familyId,
        'pemilih_record_id' => $child->id,
        'auto_added_by_father_id' => $father->id,
    ]);
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_record_id' => $otherChild->id]);
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_record_id' => $differentLocalityChild->id]);

    $this->actingAs($user)
        ->getJson(route('keluarga-pemilih.search', [
            'anchor_id' => $father->id,
            'anchor_as_father' => 1,
        ]))
        ->assertOk()
        ->assertJsonPath('voters.0.id', $otherChild->id)
        ->assertJsonPath('voters.0.match_reasons.0', 'Lokaliti sama');

    $this->actingAs($user)
        ->get(route('keluarga-pemilih.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('families.data.0.father_id', $father->id)
            ->where('families.data.0.father_name', 'ABDUL HALIM BIN MOHAMAD')
            ->where('families.data.0.member_count', 3));

    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => null])
        ->assertOk()
        ->assertJsonPath('father_id', null)
        ->assertJsonPath('removed_count', 1)
        ->assertJsonPath('removed_member_ids.0', $child->id)
        ->assertJsonPath('member_count', 2);

    $this->assertDatabaseMissing('pemilih_family_members', [
        'pemilih_family_id' => $familyId,
        'pemilih_record_id' => $child->id,
    ]);
});

it('narrows father auto-add matches to the same house or address when more than five are found', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $father = createKeluargaPemilihRecord([
        'name' => 'ABDUL HALIM BIN MOHAMAD',
        'no_rumah' => '11',
        'alamat_kediaman' => 'NO 11 JALAN MAWAR',
    ]);
    $mother = createKeluargaPemilihRecord(['name' => 'NORAINI BINTI RAHMAN']);
    $sameHouse = createKeluargaPemilihRecord([
        'name' => 'ANAK RUMAH BINTI ABDUL HALIM',
        'no_rumah' => '11',
        'alamat_kediaman' => 'ALAMAT BERBEZA',
    ]);
    $sameAddress = createKeluargaPemilihRecord([
        'name' => 'ANAK ALAMAT BINTI ABDUL HALIM',
        'no_rumah' => '20',
        'alamat_kediaman' => 'NO 11 JALAN MAWAR',
    ]);
    $unmatched = collect(range(1, 6))->map(fn (int $number): PemilihRecord => createKeluargaPemilihRecord([
        'name' => "ANAK LUAR {$number} BINTI ABDUL HALIM",
        'no_rumah' => (string) (30 + $number),
        'alamat_kediaman' => "ALAMAT LUAR {$number}",
    ]));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdul Halim',
            'pemilih_ids' => [$father->id, $mother->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $response = $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $father->id])
        ->assertOk()
        ->assertJsonPath('added_count', 2)
        ->assertJsonPath('member_count', 4);

    $addedIds = collect($response->json('added_members'))->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    expect($addedIds)->toBe(collect([$sameHouse->id, $sameAddress->id])->sort()->values()->all());

    foreach ($unmatched as $voter) {
        $this->assertDatabaseMissing('pemilih_family_members', [
            'pemilih_family_id' => $familyId,
            'pemilih_record_id' => $voter->id,
        ]);
    }
});

it('keeps all name matches when five or fewer voters qualify for father auto-add', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $father = createKeluargaPemilihRecord(['name' => 'AHMAD BIN SALLEH']);
    $mother = createKeluargaPemilihRecord(['name' => 'NORAINI BINTI RAHMAN']);
    $children = collect(range(1, 5))->map(fn (int $number): PemilihRecord => createKeluargaPemilihRecord([
        'name' => "ANAK {$number} BINTI AHMAD",
    ]));

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ahmad',
            'pemilih_ids' => [$father->id, $mother->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $father->id])
        ->assertOk()
        ->assertJsonPath('added_count', 5)
        ->assertJsonPath('member_count', 7);

    foreach ($children as $child) {
        $this->assertDatabaseHas('pemilih_family_members', [
            'pemilih_family_id' => $familyId,
            'pemilih_record_id' => $child->id,
            'auto_added_by_father_id' => $father->id,
        ]);
    }
});

it('returns auto-added children when removing the marked father', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $father = createKeluargaPemilihRecord(['name' => 'ABDUL HALIM BIN MOHAMAD']);
    $mother = createKeluargaPemilihRecord(['name' => 'NORAINI BINTI RAHMAN']);
    $child = createKeluargaPemilihRecord(['name' => 'NURUL BINTI ABDUL HALIM']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdul Halim',
            'pemilih_ids' => [$father->id, $mother->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $father->id])
        ->assertOk()
        ->assertJsonPath('added_count', 1);

    $response = $this->actingAs($user)
        ->deleteJson(route('keluarga-pemilih.members.destroy', [$familyId, $father->id]))
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('removed_active_count', 2)
        ->assertJsonPath('father_id', null)
        ->assertJsonPath('member_count', 1)
        ->assertJsonPath('family_deleted', false);

    expect(collect($response->json('removed_member_ids'))->sort()->values()->all())
        ->toBe(collect([$father->id, $child->id])->sort()->values()->all());

    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_family_id' => $familyId, 'pemilih_record_id' => $father->id]);
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_family_id' => $familyId, 'pemilih_record_id' => $child->id]);
    $this->assertDatabaseHas('pemilih_family_members', ['pemilih_family_id' => $familyId, 'pemilih_record_id' => $mother->id]);
});

it('updates a family members cula code and marks the voter for follow-up', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $voter = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ALI']);
    $unassignedVoter = createKeluargaPemilihRecord(['name' => 'SITI BINTI ALI']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Ali',
            'pemilih_ids' => [$voter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $this->actingAs($user)
        ->postJson(route('keluarga-pemilih.cula.update', $unassignedVoter->id), ['cula_code' => '3B'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('cula_code', '3B')
        ->assertJsonPath('cula_display_label', '3B - PAS LUAR KEDAH (BORNEO)');

    $this->assertDatabaseHas('pemilih_records', [
        'id' => $unassignedVoter->id,
        'cula_code' => '3B',
        'cula_display_label' => '3B - PAS LUAR KEDAH (BORNEO)',
    ]);
    $this->assertDatabaseHas('cula_work_items', [
        'pemilih_record_id' => $unassignedVoter->id,
        'marked_by' => $user->id,
    ]);
    $this->assertDatabaseMissing('pemilih_family_members', ['pemilih_record_id' => $unassignedVoter->id]);
});

it('rejects marking a binti voter as the family father', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $voter = createKeluargaPemilihRecord(['name' => 'SITI BINTI ABDULLAH']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdullah',
            'pemilih_ids' => [$voter->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $voter->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('father_id');

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'father_pemilih_record_id' => null,
    ]);
});

it('rejects a bin voter when another family member has the same bin or binti parent name', function () {
    $user = User::factory()->withModules(['keluarga-pemilih'])->create();
    $brother = createKeluargaPemilihRecord(['name' => 'AHMAD BIN ABDULLAH']);
    $sister = createKeluargaPemilihRecord(['name' => 'SITI BINTI ABDULLAH']);

    $this->actingAs($user)
        ->post(route('keluarga-pemilih.store'), [
            'name' => 'Keluarga Abdullah',
            'pemilih_ids' => [$brother->id, $sister->id],
        ])
        ->assertRedirect(route('keluarga-pemilih.index'));

    $familyId = DB::table('pemilih_families')->value('id');
    $this->actingAs($user)
        ->putJson(route('keluarga-pemilih.father.update', $familyId), ['father_id' => $brother->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('father_id');

    $this->assertDatabaseHas('pemilih_families', [
        'id' => $familyId,
        'father_pemilih_record_id' => null,
    ]);
});
