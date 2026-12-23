<?php

use Illuminate\Support\Facades\File;

test('ios splash screens include iphone 16 portrait image and media query', function () {
    $screens = json_decode(
        file_get_contents(resource_path('data/pwa-splash-screens.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $iphone16 = collect($screens)->first(
        fn (array $screen) => $screen['file'] === 'apple-splash-1179-2556.png',
    );

    expect($iphone16)->not->toBeNull()
        ->and($iphone16['media'])->toBe('(device-width: 393px) and (device-height: 852px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)')
        ->and($iphone16['media'])->not->toContain('screen and')
        ->and(public_path('pwa-splash/apple-splash-1179-2556.png'))->toBeFile();
});

test('home page includes generated ios splash screen tags', function () {
    $response = $this->get('/');

    $response->assertSuccessful()
        ->assertSee('/pwa-splash/apple-splash-1179-2556.png', false)
        ->assertSee('(device-width: 393px) and (device-height: 852px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)', false);
});

test('startup images are cached and missing files are restored', function () {
    $tmp = sys_get_temp_dir().'/bbq-splash-'.bin2hex(random_bytes(8));
    $public = public_path();
    $storage = storage_path();
    $base = base_path();
    mkdir($tmp.'/storage/app', 0755, true);
    mkdir($tmp.'/resources/data', 0755, true);
    copy(public_path('pwa-icon-512.png'), $tmp.'/pwa-icon-512.png');
    $file = 'apple-splash-320-640.png';
    file_put_contents($tmp.'/resources/data/pwa-splash-screens.json', json_encode([['file' => $file]]));
    app()->usePublicPath($tmp);
    app()->useStoragePath($tmp.'/storage');
    app()->setBasePath($tmp);

    try {
        $this->artisan('pwa:generate')->assertSuccessful();
        $image = public_path('pwa-splash/'.$file);
        expect(array_slice(getimagesize($image), 0, 2))->toBe([320, 640]);
        $hash = hash_file('sha256', $image);
        $this->artisan('pwa:generate')->expectsOutputToContain('Generated 0 of 1')->assertSuccessful();

        unlink($image);
        $this->artisan('pwa:generate')->assertSuccessful();
        expect(hash_file('sha256', $image))->toBe($hash);

        config()->set('app.name', 'New title');
        $this->artisan('pwa:generate')->assertSuccessful();
        expect(hash_file('sha256', $image))->not->toBe($hash);
    } finally {
        app()->usePublicPath($public);
        app()->useStoragePath($storage);
        app()->setBasePath($base);
        File::deleteDirectory($tmp);
    }
});
