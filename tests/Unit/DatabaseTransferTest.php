<?php

use App\Models\User;
use App\Services\CookTransfer;
use App\Services\DatabaseTransfer;
use App\Support\CookDescriptionAttachments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->artisan('migrate');
    $this->directory = sys_get_temp_dir().'/bbq-'.bin2hex(random_bytes(8));
    config(['database.backup_directory' => $this->directory]);
    $this->admin = User::factory()->create();
    DB::table('smokers')->insert(['name' => 'Kettle']);
    DB::table('cooks')->insert(['title' => 'Ribs', 'smoker_id' => 1, 'created_at' => '2026-01-01 12:00:00', 'ended_at' => '2026-01-01 18:00:00']);
    DB::table('readings')->insert(['cook_id' => 1, 'time' => '2026-01-01 13:00:00', 'probe_food' => 140, 'note' => 'Wrap']);
    $this->actingAs($this->admin);
});

afterEach(function () {
    if (isset($this->directory)) {
        File::deleteDirectory($this->directory);
    }
});

it('limits database access and requires password and restore confirmation', function () {
    $this->get(route('database.index'))->assertOk()->assertSee('Download database');
    $this->post(route('database.transfer'), ['operation' => 'restore'])->assertSessionHasErrors(['current_password', 'replace']);
    $this->actingAs(User::factory()->create())->post(route('database.transfer'))->assertForbidden();
    $this->get(route('database.index'))->assertForbidden();
});

it('backs up and restores records while clearing login tokens', function () {
    $service = app(DatabaseTransfer::class);
    $file = $service->snapshot();
    User::factory()->create();
    DB::table('readings')->delete();
    $this->artisan('bbq:restore', ['file' => $file])
        ->expectsConfirmation('Replace all application records and accounts with this trusted SQLite snapshot?', 'yes')->assertSuccessful();
    expect(User::count())->toBe(1)->and(User::first()->remember_token)->toBeNull();
    $this->assertDatabaseHas('readings', ['note' => 'Wrap']);
    $backup = array_values(array_diff(glob($this->directory.'/*.sqlite'), [$file]))[0];
    $service->restore($backup);
    expect(User::count())->toBe(2);
});

it('imports a cook without copying accounts or overwriting readings', function () {
    $response = $this->post(route('database.transfer'), ['operation' => 'export-cook', 'cook_id' => 1, 'current_password' => 'password']);
    $response->assertDownload('cook-1.json');
    $json = $response->streamedContent();
    $this->post(route('database.transfer'), ['operation' => 'import-cook', 'current_password' => 'password', 'backup' => UploadedFile::fake()->createWithContent('cook.json', $json)])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('readings', ['cook_id' => 2, 'note' => 'Wrap']);
    $this->assertDatabaseHas('cooks', ['id' => 2, 'user_id' => 1]);
    $this->assertDatabaseCount('smokers', 1);
    $this->assertDatabaseCount('users', 1);
});

it('refuses invalid backups and active cooks', function () {
    $this->post(route('database.transfer'), ['operation' => 'restore', 'current_password' => 'password', 'replace' => '1', 'backup' => UploadedFile::fake()->createWithContent('bad.sqlite', 'bad')])->assertSessionHasErrors('backup');
    DB::table('cooks')->update(['ended_at' => null]);
    $service = app(DatabaseTransfer::class);
    expect(fn () => $service->restore($service->snapshot()))->toThrow(DomainException::class);
    $this->assertDatabaseCount('readings', 1);
});

it('restores from an admin upload and signs out the previous account', function () {
    $file = app(DatabaseTransfer::class)->snapshot();
    User::factory()->create();
    $this->post(route('database.transfer'), [
        'operation' => 'restore', 'current_password' => 'password', 'replace' => '1',
        'backup' => new UploadedFile($file, 'snapshot.sqlite', test: true),
    ])->assertRedirect(route('login'));
    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
});

it('rolls back a cook with malformed readings', function () {
    $data = app(CookTransfer::class)->export(1);
    $data['readings'][0]->time = 'bad time';
    $this->post(route('database.transfer'), [
        'operation' => 'import-cook', 'current_password' => 'password',
        'backup' => UploadedFile::fake()->createWithContent('cook.json', json_encode($data)),
    ])->assertSessionHasErrors('time');
    $this->assertDatabaseCount('cooks', 1);
});

it('downloads a valid private sqlite snapshot and rejects a wrong password', function () {
    $this->post(route('database.transfer'), ['operation' => 'export', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
    $response = $this->post(route('database.transfer'), ['operation' => 'export', 'current_password' => 'password']);
    $response->assertDownload();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $file = $response->baseResponse->getFile()->getPathname();
    expect((new SQLite3($file, SQLITE3_OPEN_READONLY))->querySingle('PRAGMA integrity_check'))->toBe('ok');
});

it('transfers independent local images with both formats', function () {
    $disk = Storage::fake('public');
    $path = 'cooks/descriptions/photo.png';
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $disk->put($path, $bytes);
    DB::table('cooks')->update(['description' => '<p><img src="https://production.test/storage/'.$path.'" data-id="'.$path.'"></p>']);
    $cooks = app(CookTransfer::class);
    $database = app(DatabaseTransfer::class);
    $file = $database->snapshot();
    $json = json_encode($cooks->export(1));
    DB::table('cooks')->update(['description' => null]);
    $disk->delete($path);
    $database->restore($file);
    $cooks->import($json, 1);
    foreach (DB::table('cooks')->pluck('description') as $html) {
        expect($html)->not->toContain('production.test')->toContain('/storage/cooks/descriptions/');
        $paths = app(CookDescriptionAttachments::class)->extractPaths($html);
        expect($paths)->toHaveCount(1)->and($disk->get($paths[0]))->toBe($bytes);
    }
    expect($disk->allFiles())->toHaveCount(2);
    $invalid = json_decode($json, true);
    $invalid['readings'][0]['time'] = 'invalid';
    expect(fn () => $cooks->import(json_encode($invalid), 1))->toThrow(ValidationException::class);
    expect($disk->allFiles())->toHaveCount(2);
    $invalid['images'][$path] = base64_encode('invalid');
    expect(fn () => $cooks->import(json_encode($invalid), 1))->toThrow(DomainException::class);
});
