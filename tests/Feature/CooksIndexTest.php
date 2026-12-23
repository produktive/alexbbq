<?php

use App\Models\Cook;
use App\Models\Smoker;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->smoker = Smoker::query()->create(['name' => 'Backyard']);
});

function finishedCook(array $attributes = []): Cook
{
    return Cook::query()->create([
        'smoker_id' => test()->smoker->id,
        'title' => 'Brisket',
        'ended_at' => now()->subDay(),
        ...$attributes,
    ]);
}

function cooksIndexHtml(): string
{
    return test()->get(route('cooks'))->assertOk()->getContent();
}

test('cooks index shows title once when there is no description', function () {
    finishedCook(['description' => null]);

    $html = cooksIndexHtml();

    expect(substr_count($html, 'Brisket'))->toBe(1);
});

test('cooks index shows title above description text without duplicating it', function () {
    finishedCook(['description' => '<p>Smoked for 12 hours</p>']);

    $html = cooksIndexHtml();

    expect($html)
        ->toContain('Smoked for 12 hours')
        ->and(substr_count($html, 'Brisket'))->toBe(1);
});

test('cooks index shows title with photo indicator once when description is image-only', function () {
    $path = Cook::DESCRIPTION_ATTACHMENTS_DIRECTORY.'/photo.webp';

    finishedCook([
        'description' => '<img data-id="'.$path.'" src="/storage/'.$path.'" alt="Brisket">',
    ]);

    $html = cooksIndexHtml();

    expect(substr_count($html, 'Brisket'))->toBe(1)
        ->and($html)->toContain('fi-icon');
});

test('confirming a cook deletion updates both navigation badges down to zero', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $first = finishedCook(['user_id' => $user->id]);
    $last = finishedCook(['user_id' => $user->id]);
    finishedCook(['ended_at' => null]);

    $navbar = Livewire::test('cooks-nav-item', ['variant' => 'navbar'])->assertSet('count', 2);
    $sidebar = Livewire::test('cooks-nav-item')->assertSet('count', 2);
    $list = Livewire::test('pages::cooks.index');

    foreach ([[$first, 1], [$last, 0]] as [$cook, $remaining]) {
        $list->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $cook->id])
            ->assertNotDispatched('finished-cook-count-updated')
            ->call('callMountedAction')
            ->assertDispatched('finished-cook-count-updated', count: $remaining);

        $this->assertModelMissing($cook);
        foreach ([$navbar, $sidebar] as $badge) {
            $badge->dispatch('finished-cook-count-updated', count: $remaining)
                ->assertSet('count', $remaining);
        }
    }
});
