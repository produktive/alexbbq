<?php

use Illuminate\Support\Facades\Artisan;

test('composer setup flow produces working local reverb configuration', function () {
    $directory = sys_get_temp_dir().'/alexbbq-fresh-install-'.uniqid();
    mkdir($directory);

    $envExample = file_get_contents(base_path('.env.example'));
    $envPath = $directory.'/.env';

    file_put_contents($envPath, $envExample);

    app()->useEnvironmentPath($directory);

    Artisan::call('reverb:configure', ['--local' => true]);
    Artisan::call('webpush:configure');

    $contents = file_get_contents($envPath);

    expect($contents)
        ->toMatch('/^APP_URL=http:\/\/127\.0\.0\.1:8000$/m')
        ->toMatch('/^BROADCAST_CONNECTION=reverb$/m')
        ->toMatch('/^REVERB_HOST=127\.0\.0\.1$/m')
        ->toMatch('/^REVERB_PORT=8080$/m')
        ->toMatch('/^REVERB_SCHEME=http$/m')
        ->toMatch('/^REVERB_APP_ID=\d{6,}$/m')
        ->toMatch('/^REVERB_APP_KEY=[a-z0-9]{20}$/m')
        ->toMatch('/^REVERB_APP_SECRET=[a-z0-9]{20}$/m')
        ->toMatch('/^VAPID_PUBLIC_KEY=["\']?[A-Za-z0-9_-]+["\']?$/m')
        ->toMatch('/^VAPID_PRIVATE_KEY=["\']?[A-Za-z0-9_-]+["\']?$/m');

    preg_match('/^REVERB_APP_KEY=(.+)$/m', $contents, $matches);
    $values = [
        'APP_ENV' => 'local',
        'APP_URL' => 'http://127.0.0.1:8000',
        'BROADCAST_CONNECTION' => 'reverb',
        'REVERB_HOST' => '127.0.0.1',
        'REVERB_PORT' => '8080',
        'REVERB_SCHEME' => 'http',
        'REVERB_ALLOWED_ORIGINS' => '',
        'REVERB_APP_KEY' => trim($matches[1]),
    ];

    config()->set('broadcasting', $this->loadConfigWithEnv('broadcasting', $values));
    config()->set('reverb', $this->loadConfigWithEnv('reverb', $values));

    expect(config('broadcasting.default'))->toBe('reverb')
        ->and(config('broadcasting.connections.reverb.client.host'))->toBe('127.0.0.1')
        ->and(config('broadcasting.connections.reverb.client.port'))->toBe(8080)
        ->and(config('broadcasting.connections.reverb.client.scheme'))->toBe('http')
        ->and(config('broadcasting.connections.reverb.key'))->toMatch('/^[a-z0-9]{20}$/')
        ->and(config('reverb.apps.apps.0.allowed_origins'))
        ->toContain('127.0.0.1', 'localhost');
});
