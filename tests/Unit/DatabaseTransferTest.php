<?php

use App\Backup\Backblaze;
use App\Backup\CurrentSnapshot;
use App\Models\User;
use App\Services\CookTransfer;
use App\Services\DatabaseTransfer;
use App\Services\TransferImages;
use App\Support\CookDescriptionAttachments;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Exceptions\InvalidHealthCheck;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    app(Kernel::class)->rerouteSymfonyCommandEvents();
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

it('shares backup photos across dates and restores them after the live files are gone', function () {
    $live = Storage::fake('public');
    $disk = Storage::fake('backups');
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $key = 'images/'.hash('sha256', $bytes);
    foreach (['one', 'two'] as $name) {
        $path = "cooks/descriptions/$name.png";
        $live->put($path, $bytes);
        DB::table('cooks')->update(['description' => '<img src="/storage/'.$path.'">']);
        $this->artisan('backup:run', ['--filename' => "$name.zip"])->assertSuccessful();
        $disk->assertExists("snapshots/$name.zip");
        $live->delete($path);
    }
    expect($disk->files('images'))->toBe([$key]);
    $zip = new ZipArchive;
    expect($zip->open($disk->path('snapshots/one.zip')))->toBeTrue();
    File::ensureDirectoryExists($this->directory);
    $file = $this->directory.'/database.sqlite';
    file_put_contents($file, $zip->getFromName('database.sqlite'));
    $zip->close();

    DB::table('cooks')->update(['description' => null]);
    $transfer = app(DatabaseTransfer::class);
    $disk->put($key, 'corrupt');
    expect(fn () => $transfer->restore($file))->toThrow(DomainException::class);
    $this->assertDatabaseHas('cooks', ['title' => 'Ribs', 'description' => null]);
    $disk->put($key, $bytes);
    $transfer->restore($file);
    $paths = app(CookDescriptionAttachments::class)->extractPaths(DB::table('cooks')->value('description'));
    expect($live->get($paths[0]))->toBe($bytes);
});

it('only closes interrupted source cooks when explicitly requested', function () {
    $transfer = app(DatabaseTransfer::class);
    DB::table('cooks')->update(['ended_at' => null]);
    $file = $transfer->snapshot();
    expect(fn () => $transfer->restore($file, finishActive: true))->toThrow(DomainException::class);
    DB::table('cooks')->update(['ended_at' => now()]);
    expect(fn () => $transfer->restore($file))->toThrow(DomainException::class);
    $transfer->restore($file, finishActive: true);
    $this->assertDatabaseHas('cooks', ['ended_at' => '2026-01-01 13:00:00']);
});

it('keeps B2 disabled outside production even when explicitly enabled', function () {
    $old = $_ENV['B2_BACKUPS_ENABLED'] ?? null;
    try {
        $_ENV['B2_BACKUPS_ENABLED'] = 'true';
        expect((require config_path('filesystems.php'))['disks'])->not->toHaveKey('backblaze');
        expect((require config_path('backup.php'))['backup']['destination']['disks'])->toBe(['backups']);
    } finally {
        unset($_ENV['B2_BACKUPS_ENABLED']);
        if ($old !== null) {
            $_ENV['B2_BACKUPS_ENABLED'] = $old;
        }
    }
});

it('copies dated backups and only one copy of each shared photo to B2 in production', function () {
    $live = Storage::fake('public');
    $local = Storage::fake('backups');
    $remote = Storage::fake('backblaze');
    app()->detectEnvironment(fn () => 'production');
    app()->forgetInstance(Config::class);
    app(Kernel::class)->setArtisan(null);
    config([
        'backup.backup.destination.disks' => ['backups', 'backblaze'],
        'filesystems.disks.backblaze' => ['key' => 'fake', 'secret' => 'fake', 'region' => 'us-east-005', 'bucket' => 'test-bucket', 'root' => 'bbq'],
    ]);
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $key = 'images/'.hash('sha256', $bytes);
    $live->put('cooks/descriptions/ribs.png', $bytes);
    DB::table('cooks')->update(['description' => '<img src="/storage/cooks/descriptions/ribs.png">']);
    $this->artisan('backup:run', ['--only-to-disk' => 'backups', '--filename' => 'local.zip'])->assertSuccessful();
    expect($remote->allFiles())->toBeEmpty();
    foreach (['first.zip', 'second.zip'] as $name) {
        $this->artisan('backup:run', ['--filename' => $name])->assertSuccessful();
        $remote->assertExists("snapshots/$name");
        expect($remote->get("snapshots/$name"))->toBe($local->get("snapshots/$name"));
    }
    expect($remote->files('images'))->toBe([$key])->and($remote->get($key))->toBe($bytes);
    $remote->delete($key);
    $this->artisan('backup:run', ['--only-to-disk' => 'backblaze', '--filename' => 'remote.zip'])->assertSuccessful();
    $remote->assertExists([$key, 'snapshots/remote.zip']);
    $local->assertMissing('snapshots/remote.zip');
    $local->delete($key);
    expect(app(TransferImages::class)->readShared(hash('sha256', $bytes)))->toBe($bytes);

    config(['filesystems.disks.backblaze.secret' => null]);
    $this->artisan('backup:run', ['--filename' => 'offline.zip'])->assertFailed();
    $local->assertExists('snapshots/offline.zip');
    $remote->assertMissing('snapshots/offline.zip');
    $this->artisan('bbq:backup')->assertFailed();
    $localFiles = $local->files('snapshots');
    config(['filesystems.disks.backblaze.secret' => 'fake']);
    $this->artisan('bbq:backup')->expectsOutput('backups unchanged, skipping backup.')->assertSuccessful();
    expect($local->files('snapshots'))->toBe($localFiles);
    $this->artisan('bbq:backup')->expectsOutput('backblaze unchanged, skipping backup.')->assertSuccessful();
});

it('skips transient changes, rotates ten distinct states and refreshes forced backups', function () {
    $disk = Storage::fake('backups');
    $this->artisan('bbq:backup')->assertSuccessful();
    $original = $disk->files('snapshots');
    DB::table('users')->update(['remember_token' => 'different']);
    DB::table('sessions')->insert(['id' => 'test', 'payload' => 'session', 'last_activity' => time()]);
    DB::table('cache')->insert(['key' => 'test', 'value' => 'cache', 'expiration' => time()]);
    $this->artisan('bbq:backup')->expectsOutput('backups unchanged, skipping backup.')->assertSuccessful();
    expect($disk->files('snapshots'))->toBe($original);
    $this->travel(30)->days();
    $this->artisan('backup:monitor')->assertSuccessful();
    $health = app(CurrentSnapshot::class);
    $target = BackupDestination::create('backups', 'snapshots');
    $health->checkHealth($target);
    DB::table('cooks')->update(['title' => 'Changed']);
    expect(fn () => $health->checkHealth($target))->toThrow(InvalidHealthCheck::class);
    DB::table('cooks')->update(['title' => 'Ribs']);
    $this->artisan('bbq:backup', ['--force' => true])->assertSuccessful();
    expect($disk->files('snapshots'))->toHaveCount(1)->not->toBe($original);
    for ($i = 1; $i <= 11; $i++) {
        $this->travel(1)->minute();
        DB::table('readings')->update(['note' => "Note $i"]);
        $this->artisan('bbq:backup')->assertSuccessful();
    }
    $before = $disk->files('snapshots');
    expect($before)->toHaveCount(10);
    $this->travel(1)->minute();
    DB::table('readings')->update(['note' => 'Note 7']);
    $this->artisan('bbq:backup')->assertSuccessful();
    $after = $disk->files('snapshots');
    expect($after)->toHaveCount(10)->toContain($before[0])->not->toContain($before[5]);
    $this->artisan('backup:clean')->assertSuccessful();
    expect($disk->files('snapshots'))->toBe($after);
});

it('detects a photo replaced at the same path', function () {
    $disk = Storage::fake('backups');
    $live = Storage::fake('public');
    $path = 'cooks/descriptions/ribs.png';
    DB::table('cooks')->update(['description' => '<img src="/storage/'.$path.'">']);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    foreach ([$png, $png.'different'] as $bytes) {
        $live->put($path, $bytes);
        $this->artisan('bbq:backup')->assertSuccessful();
        $this->artisan('bbq:backup')->expectsOutput('backups unchanged, skipping backup.')->assertSuccessful();
    }
    expect($disk->files('snapshots'))->toHaveCount(2);
});

it('rejects an apparent B2 ID before listing remote objects and still saves locally', function () {
    $local = Storage::fake('backups');
    app()->detectEnvironment(fn () => 'production');
    config([
        'backup.backup.destination.disks' => ['backups', 'backblaze'],
        'filesystems.disks.backblaze' => ['driver' => 'must-not-connect', 'bucket' => str_repeat('ab', 12),
            'region' => 'us-east-005', 'key' => 'fake', 'secret' => 'fake', 'root' => 'bbq'],
    ]);
    $this->artisan('bbq:backup')->expectsOutputToContain('B2_BUCKET looks like a bucket ID')->assertFailed();
    expect($local->files('snapshots'))->toHaveCount(1);
});

it('uses a backup logger independent of laravel.log', function () {
    expect(config('backup.log_channel'))->toBe('backup')
        ->and(config('logging.channels.backup.handler_with.stream'))->toBe('php://stderr');
});

it('explains wrapped Backblaze errors without printing the request details', function () {
    $failure = new RuntimeException('listing failed', 0, new RuntimeException('NoSuchBucket: private-url'));
    expect(Backblaze::message($failure))->toContain('B2_BUCKET', 'B2_REGION')->not->toContain('private-url');
    expect(Backblaze::message(new RuntimeException('AccessDenied')))->toContain('permissions');
});

it('normalizes mixed-case B2 names and accepts a period for S3 access', function () {
    app()->detectEnvironment(fn () => 'production');
    $before = $_ENV;
    try {
        $_ENV['APP_ENV'] = 'production';
        $_ENV['B2_BACKUPS_ENABLED'] = 'true';
        $_ENV['B2_BUCKET'] = 'Alex.bbq';
        $disk = (require config_path('filesystems.php'))['disks']['backblaze'];
        expect($disk['bucket'])->toBe('alex.bbq');
        config(['filesystems.disks.backblaze' => array_merge($disk, [
            'region' => 'us-east-005', 'key' => 'fake', 'secret' => 'fake',
        ])]);
        Backblaze::validate();
        config(['filesystems.disks.backblaze.bucket' => 'alex..bbq']);
        expect(fn () => Backblaze::validate())->toThrow(InvalidArgumentException::class);
    } finally {
        $_ENV = $before;
    }
});
