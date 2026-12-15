<?php

use App\Models\Company;
use App\Models\CompanyMember;
use Inertia\Testing\AssertableInertia as Assert;

test('guest can switch locale and it is persisted in session', function () {
    $response = $this->post(route('locale.update'), [
        'locale' => 'en',
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('locale', 'en');
});

test('guest switching to invalid locale receives validation error', function () {
    $response = $this->post(route('locale.update'), [
        'locale' => 'es',
    ]);

    $response->assertSessionHasErrors(['locale']);
});

test('authenticated company member switching locale updates database and session', function () {
    $company = Company::factory()->create();
    $member = CompanyMember::factory()->create([
        'company_id' => $company->id,
        'locale' => 'fr',
    ]);

    $response = $this->actingAs($member, 'company_member')
        ->post(route('locale.update'), [
            'locale' => 'en',
        ]);

    $response->assertRedirect();
    $response->assertSessionHas('locale', 'en');

    $member->refresh();
    expect($member->locale)->toBe('en');
});

test('inertia shares locale and supported locales', function () {
    $response = $this->withSession(['locale' => 'en'])->get(route('home'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->where('locale', 'en')
        ->has('supportedLocales')
    );
});

test('locale update endpoint returns json when request expects json', function () {
    $response = $this->postJson(route('locale.update'), [
        'locale' => 'en',
    ]);

    $response->assertOk()
        ->assertJson([
            'locale' => 'en',
        ]);
});

test('all backend lang files maintain 100% EN/FR key parity and non-empty strings', function () {
    $enFiles = glob(lang_path('en/*.php'));
    $frFiles = glob(lang_path('fr/*.php'));

    $enNames = array_map('basename', $enFiles);
    $frNames = array_map('basename', $frFiles);
    sort($enNames);
    sort($frNames);

    expect($enNames)->toBe($frNames)->not->toBeEmpty();

    foreach ($enNames as $file) {
        $enDot = \Illuminate\Support\Arr::dot(require lang_path("en/{$file}"));
        $frDot = \Illuminate\Support\Arr::dot(require lang_path("fr/{$file}"));

        expect(array_diff_key($enDot, $frDot))->toBeEmpty("Keys in en/{$file} missing from fr/{$file}");
        expect(array_diff_key($frDot, $enDot))->toBeEmpty("Keys in fr/{$file} missing from en/{$file}");

        foreach ($enDot as $key => $val) {
            if (is_string($val)) {
                expect(trim($val))->not->toBeEmpty("Empty value for en/{$file} key {$key}");
            }
        }
        foreach ($frDot as $key => $val) {
            if (is_string($val)) {
                expect(trim($val))->not->toBeEmpty("Empty value for fr/{$file} key {$key}");
            }
        }
    }
});

test('all frontend i18n JSON namespaces maintain 100% EN/FR key parity and non-empty strings', function () {
    $enFiles = glob(resource_path('js/i18n/en/*.json'));
    $frFiles = glob(resource_path('js/i18n/fr/*.json'));

    $enNames = array_map('basename', $enFiles);
    $frNames = array_map('basename', $frFiles);
    sort($enNames);
    sort($frNames);

    expect($enNames)->toBe($frNames)->not->toBeEmpty();

    foreach ($enNames as $file) {
        $enData = json_decode(file_get_contents(resource_path("js/i18n/en/{$file}")), true, 512, JSON_THROW_ON_ERROR);
        $frData = json_decode(file_get_contents(resource_path("js/i18n/fr/{$file}")), true, 512, JSON_THROW_ON_ERROR);

        $enDot = \Illuminate\Support\Arr::dot($enData);
        $frDot = \Illuminate\Support\Arr::dot($frData);

        expect(array_diff_key($enDot, $frDot))->toBeEmpty("Keys in i18n/en/{$file} missing from i18n/fr/{$file}");
        expect(array_diff_key($frDot, $enDot))->toBeEmpty("Keys in i18n/fr/{$file} missing from i18n/en/{$file}");

        foreach ($enDot as $key => $val) {
            if (is_string($val)) {
                expect(trim($val))->not->toBeEmpty("Empty value for i18n/en/{$file} key {$key}");
            }
        }
        foreach ($frDot as $key => $val) {
            if (is_string($val)) {
                expect(trim($val))->not->toBeEmpty("Empty value for i18n/fr/{$file} key {$key}");
            }
        }
    }
});

test('all frontend t() translation keys exist in both EN and FR JSON catalogs', function () {
    $enDicts = [];
    $frDicts = [];

    foreach (glob(resource_path('js/i18n/en/*.json')) as $file) {
        $ns = basename($file, '.json');
        $enDicts[$ns] = \Illuminate\Support\Arr::dot(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    foreach (glob(resource_path('js/i18n/fr/*.json')) as $file) {
        $ns = basename($file, '.json');
        $frDicts[$ns] = \Illuminate\Support\Arr::dot(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));
    $missing = [];

    foreach ($iterator as $file) {
        if (! $file->isFile() || ! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
            continue;
        }
        $normalized = str_replace('\\', '/', $file->getPathname());
        if (str_contains($normalized, '/js/i18n/') || str_contains($normalized, '/js/routes/') || str_contains($normalized, '/js/actions/')) {
            continue;
        }

        $content = file_get_contents($file->getPathname());
        if (preg_match_all('/\bt\(\s*[\'"]([a-z_]+):([a-zA-Z0-9_.]+)[\'"]/', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                [$full, $ns, $key] = [$match[0], $match[1], $match[2]];
                if (! isset($enDicts[$ns][$key]) || ! isset($frDicts[$ns][$key])) {
                    $missing[] = "{$normalized} -> {$ns}:{$key}";
                }
            }
        }
    }

    expect($missing)->toBeEmpty('Missing i18n keys referenced in frontend: '.implode(', ', $missing));
});
