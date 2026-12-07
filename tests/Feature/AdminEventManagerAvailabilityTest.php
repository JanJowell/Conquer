<?php

use App\Models\Event;
use App\Models\User;
use App\Services\EventReviewWorkflow;

function managerAvailabilityEvent(User $manager, array $overrides = []): Event
{
    return Event::create(array_merge([
        'title' => 'Existing Managed Event '.uniqid(),
        'slug' => 'existing-managed-event-'.uniqid(),
        'description' => 'An existing manager assignment.',
        'venue' => 'Bacoor City',
        'event_date' => '2030-06-10',
        'event_end_date' => '2030-06-10',
        'start_time' => '07:00',
        'end_time' => '10:00',
        'registration_deadline' => '2030-06-01',
        'status' => 'draft',
        'organized_by' => 'Racetech',
        'interest_type' => 'Marathon',
        'manager_id' => $manager->id,
    ], $overrides));
}

function managerAvailabilityPayload(array $overrides = []): array
{
    return array_merge([
        'title' => 'New Managed Event '.uniqid(),
        'description' => 'A proposed manager assignment.',
        'venue' => 'Imus City',
        'event_date' => '2030-06-10',
        'event_end_date' => '2030-06-10',
        'start_time' => '09:00',
        'end_time' => '12:00',
        'registration_deadline' => '2030-06-01',
        'organized_by' => 'Racetech',
        'interest_type' => 'Marathon',
    ], $overrides);
}

test('event manager cannot assign a manager to overlapping event times', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    $existing = managerAvailabilityEvent($manager, ['title' => 'Morning Marathon']);

    $response = $this->actingAs($admin)
        ->post(route('admin.events.store'), managerAvailabilityPayload([
            'manager_id' => $manager->id,
        ]))
        ->assertSessionHasErrors('manager_id');

    $message = $response->getSession()->get('errors')->first('manager_id');

    expect($message)->toContain($existing->title)
        ->and($message)->toContain('unavailable')
        ->and(Event::where('title', 'like', 'New Managed Event%')->exists())->toBeFalse();
});

test('back to back events do not create a manager conflict', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    managerAvailabilityEvent($manager);

    $title = 'Back to Back Event '.uniqid();

    $this->actingAs($admin)
        ->post(route('admin.events.store'), managerAvailabilityPayload([
            'title' => $title,
            'start_time' => '10:00',
            'end_time' => '13:00',
            'manager_id' => $manager->id,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(Event::where('title', $title)->value('manager_id'))->toBe($manager->id);
});

test('multi day event overlap blocks an assigned manager', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    managerAvailabilityEvent($manager, [
        'event_date' => '2030-06-09',
        'event_end_date' => '2030-06-11',
        'start_time' => '08:00',
        'end_time' => '18:00',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.events.store'), managerAvailabilityPayload([
            'manager_id' => $manager->id,
        ]))
        ->assertSessionHasErrors('manager_id');
});

test('event manager cannot create a conflicting event for themselves', function () {
    $manager = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    managerAvailabilityEvent($manager);

    $this->actingAs($manager)
        ->post(route('admin.events.store'), managerAvailabilityPayload([
            'manager_id' => null,
        ]))
        ->assertSessionHasErrors('manager_id');
});

test('editing an event does not conflict with its own schedule', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    $event = managerAvailabilityEvent($manager);

    $this->actingAs($admin)
        ->put(route('admin.events.update', $event), managerAvailabilityPayload([
            'title' => $event->title,
            'manager_id' => $manager->id,
            'start_time' => '07:00',
            'end_time' => '10:00',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.events.show', $event));
});

test('a manager cannot edit or reassign another managers event', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    $otherManager = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    managerAvailabilityEvent($manager, ['title' => 'Manager Busy Event']);
    $event = managerAvailabilityEvent($otherManager, [
        'title' => 'Event Being Reassigned',
        'event_date' => '2030-06-12',
        'event_end_date' => '2030-06-12',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.events.update', $event), managerAvailabilityPayload([
            'title' => $event->title,
            'manager_id' => $manager->id,
        ]))
        ->assertForbidden();

    expect($event->fresh()->manager_id)->toBe($otherManager->id)
        ->and($event->fresh()->event_date->format('Y-m-d'))->toBe('2030-06-12');
});

test('date overlap is treated conservatively when event times are incomplete', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = $admin;
    managerAvailabilityEvent($manager, [
        'start_time' => null,
        'end_time' => null,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.events.store'), managerAvailabilityPayload([
            'manager_id' => $manager->id,
            'start_time' => null,
            'end_time' => null,
        ]))
        ->assertSessionHasErrors('manager_id');
});

test('event form includes only the current managers schedule and no reassignment selector', function () {
    $admin = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $manager = User::factory()->create([
        'role' => User::ROLE_EVENT_MANAGER,
        'name' => 'Available Test Manager',
    ]);
    managerAvailabilityEvent($manager, ['title' => 'Other Manager Private Schedule']);
    managerAvailabilityEvent($admin, ['title' => 'Own Schedule Conflict']);

    $this->actingAs($admin)
        ->get(route('admin.events.create'))
        ->assertOk()
        ->assertDontSee('name="manager_id"', false)
        ->assertSee('Own Schedule Conflict')
        ->assertDontSee('Other Manager Private Schedule');
});

test('create edit and revision forms expose a private schedule warning with the correct exclusions', function (string $mode) {
    $manager = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $other = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $booking = managerAvailabilityEvent($manager, ['title' => 'Owned booking', 'end_time' => '10:00:30']);
    managerAvailabilityEvent($other, ['title' => 'Other manager private booking']);
    managerAvailabilityEvent($manager, ['title' => 'Cancelled booking'])
        ->forceFill(['cancelled_at' => now(), 'status' => 'cancelled'])->save();
    $event = null;
    if ($mode !== 'create') {
        $event = managerAvailabilityEvent($manager, ['title' => 'Event being edited',
            'event_date' => '2030-06-11', 'event_end_date' => '2030-06-11',
            'banner_image' => 'events/banners/synthetic.png', 'type_details' => ['cutoff_time' => '3 hours']]);
        if ($mode === 'revision') {
            $event->categories()->create(['name' => '5K Open', 'distance_km' => 5, 'status' => 'open',
                'scheduled_start_date' => '2030-06-11', 'scheduled_end_date' => '2030-06-11',
                'scheduled_start_time' => '07:00', 'scheduled_end_time' => '10:00', 'price_cents' => 0]);
            $event = approveEventSetupForTest($event);
            $event = app(EventReviewWorkflow::class)->startRevision($event, $manager, $event->review_version);
        }
    }
    $countBefore = Event::count();
    $response = $this->actingAs($manager)->get($event ? route('admin.events.edit', $event) : route('admin.events.create'))
        ->assertOk()->assertSee('data-event-manager-availability', false)
        ->assertDontSee('name="manager_id"', false);
    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($dom);
    $warning = $xpath->query('//*[@data-event-manager-availability]')->item(0);
    expect($warning->getAttribute('data-manager-id'))->toBe((string) $manager->id)
        ->and($xpath->query('.//*[@role="status" and @aria-live="polite"]', $warning)->length)->toBe(1);
    $data = json_decode($xpath->query('//script[@data-event-manager-schedules]')->item(0)->textContent, true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($data))->toBe([$manager->id])
        ->and(array_column($data[$manager->id], 'id'))->toBe([$booking->id])
        ->and($data[$manager->id][0]['end_time'])->toBe('10:00:30')
        ->and(Event::count())->toBe($countBefore);
})->with(['create', 'edit', 'revision']);

test('booking titles cannot break out of the schedule JSON into executable markup', function () {
    $manager = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $title = '</script><img id="availability-xss" src=x onerror=alert(1)>';
    managerAvailabilityEvent($manager, ['title' => $title]);
    $response = $this->actingAs($manager)->get(route('admin.events.create'))->assertOk();
    expect($response->getContent())->not->toContain($title)
        ->and($response->getContent())->toContain('\\u003C');
});

test('the server still rejects a booking added after the edit page was loaded and retains input', function () {
    $manager = User::factory()->create(['role' => User::ROLE_EVENT_MANAGER]);
    $event = managerAvailabilityEvent($manager, ['title' => 'Unchanged draft']);
    $this->actingAs($manager)->get(route('admin.events.edit', $event))->assertOk();
    $conflict = managerAvailabilityEvent($manager, ['title' => 'Later booking']);
    $response = $this->put(route('admin.events.update', $event), managerAvailabilityPayload([
        'title' => 'Retained proposed title', 'review_version' => $event->review_version, 'intent' => 'draft',
    ]))->assertSessionHasErrors('manager_id')->assertSessionHasInput('title', 'Retained proposed title');
    expect($response->getSession()->get('errors')->first('manager_id'))->toContain($conflict->title);
    expect($event->fresh()->title)->toBe('Unchanged draft')->and(Event::count())->toBe(2);
});
