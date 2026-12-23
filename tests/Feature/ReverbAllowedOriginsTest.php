<?php

test('local reverb origins include localhost alias for 127.0.0.1 app url', function () {
    $config = $this->loadConfigWithEnv('reverb', [
        'APP_ENV' => 'local',
        'APP_URL' => 'http://127.0.0.1:8000',
        'REVERB_ALLOWED_ORIGINS' => '',
    ]);

    expect($config['apps']['apps'][0]['allowed_origins'])
        ->toContain('127.0.0.1', 'localhost');
});

test('reverb allowed origins normalize full urls to hostnames', function () {
    $config = $this->loadConfigWithEnv('reverb', [
        'REVERB_ALLOWED_ORIGINS' => 'http://127.0.0.1:8000,http://localhost:8000',
    ]);

    expect($config['apps']['apps'][0]['allowed_origins'])
        ->toBe(['127.0.0.1', 'localhost']);
});
