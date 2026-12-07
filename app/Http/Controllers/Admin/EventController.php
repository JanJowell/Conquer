<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Checkpoint;
use App\Models\CommunityPost;
use App\Models\Event;
use App\Models\EventPaymentMethod;
use App\Models\SavedPaymentOption;
use App\Models\User;
use App\Rules\CategoryCourseMap;
use App\Services\EventCancellation;
use App\Services\EventCleanup;
use App\Services\EventManagerAvailability;
use App\Services\EventPaymentSelection;
use App\Services\EventReactivation;
use App\Services\EventReviewWorkflow;
use App\Services\EventRevisionComparison;
use App\Services\EventSubmissionRequirements;
use App\Services\EventVenueSelection;
use App\Services\PhilippineLocations;
use App\Support\CutoffDuration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EventController extends Controller
{
    public function __construct(
        private readonly EventManagerAvailability $managerAvailability,
        private readonly EventVenueSelection $venueSelection,
        private readonly PhilippineLocations $venueLocations,
        private readonly EventPaymentSelection $paymentSelection
    ) {}

    public function index(Request $request): View
    {
        $user = auth()->user();
        $interestTypes = $this->eventInterestTypes();

        $request->validate(['archive' => ['nullable', Rule::in(['active', 'archived', 'all'])]]);
        // Keep old "all" bookmarks usable, but the two sections never mix lists.
        $archiveFilter = $request->input('archive') === 'archived' ? 'archived' : 'active';
        $cleanup = app(EventCleanup::class);
        $cancellation = app(EventCancellation::class);
        $cancellationAvailable = $cancellation->available();
        $cleanupAvailable = $cleanup->available();

        $this->completePastUpcomingEvents($user);

        $events = Event::query()
            ->whereNull('revision_of_id')
            ->visibleToStaff($user)
            ->when($cleanupAvailable, fn ($query) => $archiveFilter === 'archived'
                ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at'))
            ->when(! $cleanupAvailable && $archiveFilter === 'archived', fn ($query) => $query->whereRaw('1 = 0'))
            ->with(['manager', 'activeRevision' => fn ($query) => $query->visibleToStaff($user)])
            ->withCount(['categories', 'registrations', 'raceResults'])
            ->when($user->managesAssignedEventsOnly(), function ($query) use ($user) {
                $query->where('manager_id', $user->id);
            })
            ->when($archiveFilter === 'active' && $request->filled('review_status'), fn ($query) => $query->where(fn ($inner) => $inner
                ->where('review_status', $request->string('review_status')->value())
                ->orWhereHas('activeRevision', fn ($revision) => $revision->visibleToStaff($user)
                    ->where('review_status', $request->string('review_status')->value()))))
            ->when($archiveFilter === 'active' && $request->filled('status') && $request->string('status')->value() === 'draft', function ($query) {
                $query->where('status', 'draft');
            })
            ->when($archiveFilter === 'active' && $request->filled('status') && $request->string('status')->value() !== 'draft', function ($query) {
                $query->where('status', '!=', 'draft');
            })
            ->when($request->filled('interest_type'), function ($query) use ($request) {
                $query->where('interest_type', $request->string('interest_type'));
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search');

                $query->where(function ($inner) use ($search) {
                    $inner->where('title', 'like', "%{$search}%")
                        ->orWhere('venue', 'like', "%{$search}%")
                        ->orWhere('interest_type', 'like', "%{$search}%");
                });
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString()
            ->appends(['archive' => $archiveFilter])
            ->appends($archiveFilter === 'archived' ? ['status' => null, 'review_status' => null] : []);

        if ($archiveFilter === 'active' && $request->filled('status') && $request->string('status')->value() !== 'draft') {
            $events->setCollection($events->getCollection()
                ->filter(fn (Event $event) => $event->effective_status === $request->string('status')->value())
                ->values());
        }

        $cleanupActions = $user->isSuperAdmin() && $cleanupAvailable
            ? $events->getCollection()->mapWithKeys(fn (Event $event) => [$event->id => $cleanup->actionFor($event)])
            : collect();

        return view('admin.events.index', compact('events', 'interestTypes', 'cleanupAvailable', 'cleanupActions', 'archiveFilter', 'cleanup', 'cancellation', 'cancellationAvailable'));
    }

    public function create(): View
    {
        $interestTypes = $this->eventInterestTypes();
        $categoryTypes = $this->categoryTypes();
        $distanceOptions = $this->distanceOptions();
        $paymentMethods = EventPaymentMethod::providers();

        $managers = User::query()
            ->whereKey(auth()->id())
            ->whereIn('role', [User::ROLE_EVENT_MANAGER, User::ROLE_LEGACY_ADMIN])
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
        $managerSchedules = $this->managerSchedules($managers->pluck('id')->all());
        $venueLocationsAvailable = $this->venueLocations->available();
        $savedPaymentOptions = SavedPaymentOption::availableTo(auth()->user())->where('is_enabled', true)->orderBy('label')->orderBy('id')->get();

        return view('admin.events.create', compact('interestTypes', 'managers', 'managerSchedules', 'categoryTypes', 'distanceOptions', 'paymentMethods', 'venueLocationsAvailable', 'savedPaymentOptions'));
    }

    public function show(Event $event): View
    {
        abort_unless($this->canAccessEvent($event), 403);

        $event->load([
            'manager',
            'paymentMethods',
            'categories' => fn ($query) => $query->withCount('registrations')->orderBy('distance_km'),
            'announcements' => fn ($query) => $query->latest()->take(5),
        ])->loadCount(['categories', 'registrations', 'raceResults']);

        $participantStatusCounts = $event->registrations()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $recentRegistrations = $event->registrations()
            ->with(['user', 'category'])
            ->latest('registered_at')
            ->latest('id')
            ->take(8)
            ->get();
        $readinessErrors = $event->publicReadinessErrors();
        if (! $event->isReviewPublished()) {
            $readinessErrors = [...$readinessErrors, ...app(EventSubmissionRequirements::class)->errors($event)];
        }

        $event->load(['reviews.actor']);
        $activeRevision = Event::query()->where('revision_of_id', $event->id)
            ->visibleToStaff(auth()->user())
            ->when($event->isCancelled() && app(EventReactivation::class)->available(),
                fn ($query) => $query->whereHas('revisionRequest', fn ($request) => $request->where('purpose', 'reactivation')))
            ->whereIn('review_status', ['draft', 'changes_requested', 'pending_review'])->latest('id')->first();
        $revisionComparison = $event->revision_of_id
            ? app(EventRevisionComparison::class)->build($event) : null;
        $revisionHistory = Event::where('revision_of_id', $event->id)
            ->whereHas('reviews', fn ($reviews) => $reviews->where('action', 'submit'))
            ->latest('id')->get(['id', 'review_status', 'revision_of_id']);
        $reviewSnapshot = app(EventReviewWorkflow::class)->snapshot($event);

        return view('admin.events.show', compact('event', 'participantStatusCounts', 'recentRegistrations', 'readinessErrors', 'activeRevision', 'revisionComparison', 'revisionHistory', 'reviewSnapshot'));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $submit = $this->submissionIntent($request);
        $paymentSelection = $this->paymentSelection->prepare($request);
        if ($paymentSelection !== null) {
            $request->merge(['payment_methods' => [], 'payment_methods_submitted' => false]);
        }
        $venueSelection = $this->venueSelection->prepare($request);
        $request->merge(['venue' => $venueSelection['label']]);
        $usesSegmentedDistances = $this->usesSegmentedCategoryDistances($request->input('interest_type'));
        $eventStartDate = $request->input('event_date');
        $eventEndDate = $request->input('event_end_date', $submit ? null : $eventStartDate);
        $request->merge([
            'event_end_date' => $eventEndDate,
            'payment_methods' => $this->filledPaymentMethodRows($request->input('payment_methods', [])),
            'categories' => $this->categoryRowsWithScheduleDates(
                $this->filledCategoryRows($request->input('categories', [])),
                $eventStartDate
            ),
        ]);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'venue' => ['required', 'string', 'max:255'],
            'event_date' => ['required', 'date'],
            'event_end_date' => ['required', 'date', 'after_or_equal:event_date'],
            'start_time' => ['nullable', 'required_with:end_time', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'registration_deadline' => ['nullable', 'date', 'before_or_equal:event_date'],
            'banner_image' => ['nullable', 'string', 'max:255'],
            'banner_image_upload' => ['nullable', 'image', 'max:4096'],
            'interest_type' => ['required', Rule::in($this->eventInterestTypes())],
            'manager_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('role', [User::ROLE_EVENT_MANAGER, User::ROLE_LEGACY_ADMIN])),
            ],
            'payment_methods_submitted' => ['nullable', 'boolean'],
            'payment_methods' => ['nullable', 'array'],
            'payment_methods.*.provider' => ['required', 'distinct', Rule::in(array_keys(EventPaymentMethod::providers()))],
            'payment_methods.*.account_name' => ['nullable', 'string', 'max:255'],
            'payment_methods.*.account_number' => ['nullable', 'string', 'max:255'],
            'payment_methods.*.instructions' => ['nullable', 'string', 'max:5000'],
            'payment_methods.*.is_enabled' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array'],
            'categories.*.category_type' => ['required', Rule::in(array_keys($this->categoryTypes()))],
            'categories.*.custom_category_name' => ['nullable', 'required_if:categories.*.category_type,custom', 'string', 'max:255'],
            'categories.*.distance_option' => [Rule::requiredIf(! $usesSegmentedDistances), 'nullable', Rule::in(array_keys($this->distanceOptions()))],
            'categories.*.custom_distance_km' => ['nullable', 'required_if:categories.*.distance_option,custom', 'numeric', 'min:0.01'],
            'categories.*.distance_unit' => [Rule::requiredIf(! $usesSegmentedDistances), 'nullable', Rule::in(array_keys(Category::distanceUnits()))],
            'categories.*.scheduled_start_date' => ['required', 'date'],
            'categories.*.scheduled_start_time' => ['required', 'date_format:H:i'],
            'categories.*.scheduled_end_date' => ['required', 'date'],
            'categories.*.scheduled_end_time' => ['required', 'date_format:H:i'],
            'categories.*.description' => ['nullable', 'string'],
            'categories.*.qualification_notes' => ['nullable', 'string', 'max:5000'],
            'categories.*.participation_mode' => ['required', Rule::in([Category::PARTICIPATION_INDIVIDUAL, Category::PARTICIPATION_GROUP])],
            'categories.*.group_min_members' => ['nullable', 'required_if:categories.*.participation_mode,group', 'integer', 'min:2', 'max:100'],
            'categories.*.group_max_members' => ['nullable', 'required_if:categories.*.participation_mode,group', 'integer', 'min:2', 'max:100'],
            'categories.*.requires_medical_certificate' => ['sometimes', 'boolean'],
            'categories.*.checkpoint_map_image_upload' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'categories.*.course_map' => ['nullable', new CategoryCourseMap],
            'categories.*.slot_limit' => ['nullable', 'integer', 'min:1'],
            'categories.*.price_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'categories.*.price_currency' => ['required', 'string', 'size:3'],
            'categories.*.payment_provider' => ['nullable', Rule::in(array_keys(Category::paymentMethods()))],
            'categories.*.payment_account_name' => ['nullable', 'string', 'max:255'],
            'categories.*.payment_account_number' => ['nullable', 'string', 'max:255'],
            'categories.*.payment_instructions' => ['nullable', 'string', 'max:5000'],
            'categories.*.status' => ['required', 'in:open,closed,draft'],
            ...$this->categoryTypeDetailValidationRules($request->input('interest_type')),
            ...$this->typeDetailValidationRules($request, null),
            ...$this->submissionValidationRules($request),
        ]);

        if ($errors = $this->eventScheduleErrors($validated)) {
            return back()->withErrors($errors)->withInput();
        }

        if ($user->managesAssignedEventsOnly()) {
            $validated['manager_id'] = $user->id;
        }

        if ($errors = $this->managerAvailabilityErrors($validated)) {
            return back()->withErrors($errors)->withInput();
        }

        if ($errors = $this->categorySetupErrors($validated['categories'] ?? [], $validated)) {
            return back()->withErrors($errors)->withInput();
        }

        $this->validateSubmissionStart($validated, $submit);
        $this->validateSubmissionMaps($validated, $submit);

        if ($errors = $this->paymentMethodSetupErrors($validated['payment_methods'] ?? [])) {
            return back()->withErrors($errors)->withInput();
        }

        $categoryRows = $validated['categories'] ?? [];
        $paymentMethodRows = $validated['payment_methods'] ?? [];
        $paymentMethodsSubmitted = $request->boolean('payment_methods_submitted');
        unset($validated['categories'], $validated['payment_methods'], $validated['payment_methods_submitted']);
        $this->normalizeTypeDetails($validated, $request);

        $validated['status'] = 'draft';

        $bannerUpload = $request->file('banner_image_upload');
        unset($validated['banner_image_upload']);

        $event = DB::transaction(function () use ($validated, $categoryRows, $paymentMethodRows, $paymentMethodsSubmitted, $paymentSelection, $venueSelection, $user, $bannerUpload, $submit) {
            if ($bannerUpload) {
                $validated['banner_image'] = $this->storeSetupUpload($bannerUpload, 'events/banners');
            }
            $event = Event::create([
                ...$validated,
                ...$this->venueSelection->persist($venueSelection, $user),
                'slug' => Str::slug($validated['title'].'-'.time()),
            ]);

            if ($paymentSelection === null && $paymentMethodsSubmitted) {
                $this->syncPaymentMethods($event, $paymentMethodRows);
            }

            $this->createCategoriesForEvent($event, $categoryRows);
            if ($paymentSelection !== null) {
                $this->paymentSelection->sync($event, $paymentSelection, $user);
            }
            $event->refreshAutomaticStatus();

            return $submit ? $this->submitSavedSetup($event, $user) : $event;
        });

        return redirect()
            ->route('admin.events.show', $event)
            ->with('success', $submit
                ? 'Event submitted for Admin review. It is not public until approved.'
                : 'Draft saved privately. Complete the setup, then submit it for Admin approval and publication.');
    }

    public function edit(Event $event): View
    {
        abort_unless($this->canAccessEvent($event), 403);

        $event->load([
            'categories' => fn ($query) => $query->withCount(['registrations', 'raceResults'])->orderBy('distance_km')->orderBy('name'),
            'paymentMethods',
            'savedVenue',
        ])->loadCount(['categories', 'registrations', 'raceResults']);
        $interestTypes = $this->eventInterestTypes();
        $categoryTypes = $this->categoryTypes();
        $distanceOptions = $this->distanceOptions();
        $paymentMethods = EventPaymentMethod::providers();
        $categoryRows = $event->categories
            ->map(fn (Category $category) => $this->categoryRowForEditing($category))
            ->values()
            ->all();

        $managers = User::query()
            ->whereKey(auth()->id())
            ->whereIn('role', [User::ROLE_EVENT_MANAGER, User::ROLE_LEGACY_ADMIN])
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
        $managerSchedules = $this->managerSchedules($managers->pluck('id')->all(), $event->revision_of_id ?: $event->id);
        $venueLocationsAvailable = $this->venueLocations->available();

        $savedPaymentOptions = SavedPaymentOption::availableTo(auth()->user())->where('is_enabled', true)->orderBy('label')->orderBy('id')->get();

        return view('admin.events.edit', compact('event', 'interestTypes', 'managers', 'managerSchedules', 'categoryTypes', 'distanceOptions', 'paymentMethods', 'categoryRows', 'venueLocationsAvailable', 'savedPaymentOptions'));
    }

    public function update(Request $request, Event $event): RedirectResponse
    {
        abort_unless($this->canAccessEvent($event), 403);

        $user = $request->user();
        $submit = $this->submissionIntent($request, $event);
        $paymentSelection = $this->paymentSelection->prepare($request, $event);
        if ($paymentSelection !== null) {
            $request->merge(['payment_methods' => [], 'payment_methods_submitted' => false]);
        }
        $venueSelection = $this->venueSelection->prepare($request, $event);
        $request->merge(['venue' => $venueSelection['label']]);
        $usesSegmentedDistances = $this->usesSegmentedCategoryDistances($request->input('interest_type'));
        $eventStartDate = $request->input('event_date');
        $eventEndDate = $request->input('event_end_date', $submit ? null : $eventStartDate);
        $request->merge([
            'event_end_date' => $eventEndDate,
            'payment_methods' => $this->filledPaymentMethodRows($request->input('payment_methods', [])),
            'categories' => $this->categoryRowsWithScheduleDates(
                $this->filledCategoryRows($request->input('categories', [])),
                $eventStartDate
            ),
        ]);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'venue' => ['required', 'string', 'max:255'],
            'event_date' => ['required', 'date'],
            'event_end_date' => ['required', 'date', 'after_or_equal:event_date'],
            'start_time' => ['nullable', 'required_with:end_time', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'registration_deadline' => ['nullable', 'date', 'before_or_equal:event_date'],
            'banner_image' => ['nullable', 'string', 'max:255'],
            'banner_image_upload' => ['nullable', 'image', 'max:4096'],
            'interest_type' => ['required', Rule::in($this->eventInterestTypes())],
            'manager_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('role', [User::ROLE_EVENT_MANAGER, User::ROLE_LEGACY_ADMIN])),
            ],
            'payment_methods_submitted' => ['nullable', 'boolean'],
            'payment_methods' => ['nullable', 'array'],
            'payment_methods.*.provider' => ['required', 'distinct', Rule::in(array_keys(EventPaymentMethod::providers()))],
            'payment_methods.*.account_name' => ['nullable', 'string', 'max:255'],
            'payment_methods.*.account_number' => ['nullable', 'string', 'max:255'],
            'payment_methods.*.instructions' => ['nullable', 'string', 'max:5000'],
            'payment_methods.*.is_enabled' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array'],
            'categories.*.id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where(
                fn ($query) => $query->where('event_id', $event->id)
            )],
            'categories.*.category_type' => ['required', Rule::in(array_keys($this->categoryTypes()))],
            'categories.*.custom_category_name' => ['nullable', 'required_if:categories.*.category_type,custom', 'string', 'max:255'],
            'categories.*.distance_option' => [Rule::requiredIf(! $usesSegmentedDistances), 'nullable', Rule::in(array_keys($this->distanceOptions()))],
            'categories.*.custom_distance_km' => ['nullable', 'required_if:categories.*.distance_option,custom', 'numeric', 'min:0.01'],
            'categories.*.distance_unit' => [Rule::requiredIf(! $usesSegmentedDistances), 'nullable', Rule::in(array_keys(Category::distanceUnits()))],
            'categories.*.scheduled_start_date' => ['required', 'date'],
            'categories.*.scheduled_start_time' => ['required', 'date_format:H:i'],
            'categories.*.scheduled_end_date' => ['required', 'date'],
            'categories.*.scheduled_end_time' => ['required', 'date_format:H:i'],
            'categories.*.description' => ['nullable', 'string'],
            'categories.*.qualification_notes' => ['nullable', 'string', 'max:5000'],
            'categories.*.participation_mode' => ['required', Rule::in([Category::PARTICIPATION_INDIVIDUAL, Category::PARTICIPATION_GROUP])],
            'categories.*.group_min_members' => ['nullable', 'required_if:categories.*.participation_mode,group', 'integer', 'min:2', 'max:100'],
            'categories.*.group_max_members' => ['nullable', 'required_if:categories.*.participation_mode,group', 'integer', 'min:2', 'max:100'],
            'categories.*.requires_medical_certificate' => ['sometimes', 'boolean'],
            'categories.*.checkpoint_map_image_upload' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'categories.*.course_map' => ['nullable', new CategoryCourseMap],
            'categories.*.slot_limit' => ['nullable', 'integer', 'min:1'],
            'categories.*.price_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'categories.*.price_currency' => ['required', 'string', 'size:3'],
            'categories.*.payment_provider' => ['nullable', Rule::in(array_keys(Category::paymentMethods()))],
            'categories.*.payment_account_name' => ['nullable', 'string', 'max:255'],
            'categories.*.payment_account_number' => ['nullable', 'string', 'max:255'],
            'categories.*.payment_instructions' => ['nullable', 'string', 'max:5000'],
            'categories.*.status' => ['required', 'in:open,closed,draft'],
            ...$this->categoryTypeDetailValidationRules($request->input('interest_type')),
            ...$this->typeDetailValidationRules($request, $event),
            ...$this->submissionValidationRules($request, $event),
        ]);

        if ($errors = $this->eventScheduleErrors($validated)) {
            return back()->withErrors($errors)->withInput();
        }

        if ($user->managesAssignedEventsOnly()) {
            $validated['manager_id'] = $user->id;
        }

        if ($errors = $this->managerAvailabilityErrors($validated, $event->revision_of_id ?: $event->id)) {
            return back()->withErrors($errors)->withInput();
        }

        if ($errors = $this->categorySetupErrors($validated['categories'] ?? [], $validated)) {
            return back()->withErrors($errors)->withInput();
        }

        $this->validateSubmissionStart($validated, $submit);
        $this->validateSubmissionMaps($validated, $submit, $event);

        if ($errors = $this->paymentMethodSetupErrors($validated['payment_methods'] ?? [])) {
            return back()->withErrors($errors)->withInput();
        }

        if ($errors = $this->existingCategoryScheduleErrors($event, $validated)) {
            return back()->withErrors($errors)->withInput();
        }

        $categoryRows = $validated['categories'] ?? [];
        $paymentMethodRows = $validated['payment_methods'] ?? [];
        $paymentMethodsSubmitted = $request->boolean('payment_methods_submitted');
        unset($validated['categories'], $validated['payment_methods'], $validated['payment_methods_submitted']);
        $this->normalizeTypeDetails($validated, $request, $event);

        $bannerUpload = $request->file('banner_image_upload');
        unset($validated['banner_image_upload']);

        $event = DB::transaction(function () use ($event, $validated, $categoryRows, $paymentMethodRows, $paymentMethodsSubmitted, $paymentSelection, $venueSelection, $user, $bannerUpload, $submit) {
            if ($bannerUpload) {
                $validated['banner_image'] = $this->storeSetupUpload($bannerUpload, 'events/banners');
            }
            $event->update([
                ...$validated,
                ...$this->venueSelection->persist($venueSelection, $user),
                'slug' => Str::slug($validated['title'].'-'.$event->id),
            ]);

            if ($paymentSelection === null && $paymentMethodsSubmitted) {
                $this->syncPaymentMethods($event, $paymentMethodRows);
            }

            $this->updateOrCreateCategoriesForEvent($event, $categoryRows);
            if ($paymentSelection !== null) {
                $this->paymentSelection->sync($event, $paymentSelection, $user);
            }
            $event->refreshAutomaticStatus();

            return $submit ? $this->submitSavedSetup($event, $user) : $event;
        });

        return redirect()->route('admin.events.show', $event)->with('success', $submit
            ? 'Event submitted for Admin review. It is not public until approved.'
            : 'Draft updated. Submit it for Admin review when ready; saving does not publish it.');
    }

    public function destroy(Event $event): RedirectResponse
    {
        abort_unless($this->canAccessEvent($event), 403);

        if ($event->reviews()->exists() || $event->revision_of_id) {
            return back()->with('error', 'Reviewed submissions and revision history cannot be deleted.');
        }

        $event->loadCount(['categories', 'registrations', 'raceResults']);
        $checkpointsCount = Checkpoint::where('event_id', $event->id)->count();
        $communityPostsCount = CommunityPost::where('event_id', $event->id)->count();
        $dependentCount = $event->categories_count
            + $event->registrations_count
            + $event->race_results_count
            + $checkpointsCount
            + $communityPostsCount;

        if ($dependentCount > 0) {
            return back()->with('error', 'This event has related setup, registrations, results, checkpoints, or community posts. Mark it completed instead of deleting it.');
        }

        $event->delete();

        return back()->with('success', 'Event deleted successfully.');
    }

    private function canAccessEvent(Event $event): bool
    {
        return auth()->user()->canManageEvent($event);
    }

    private function eventInterestTypes(): array
    {
        return config('conquer.event_interest_types', []);
    }

    private function submissionIntent(Request $request, ?Event $event = null): bool
    {
        $data = $request->validate(['intent' => ['sometimes', 'required', Rule::in(['draft', 'submit'])]]);
        // Previously opened forms/integrations retain private draft-only behavior.
        $submit = ($data['intent'] ?? 'draft') === 'submit';
        if ($submit) {
            // Validate the reference date before dependent date comparisons run.
            $request->validate(['event_date' => ['required', 'date']]);
        }
        if ($submit && $event) {
            $version = $request->validate(['review_version' => ['required', 'integer', 'min:0']]);
            if ((int) $version['review_version'] !== $event->review_version) {
                throw ValidationException::withMessages(['review_version' => 'This draft changed. Reload it before submitting for review.']);
            }
        }
        if ($submit) {
            // Only a saved banner or a validated new upload can satisfy this field.
            $request->merge(['banner_image' => $event?->banner_image]);
        }

        return $submit;
    }

    private function submissionValidationRules(Request $request, ?Event $event = null): array
    {
        if ($request->input('intent') !== 'submit') {
            return [];
        }

        return [
            'description' => ['required', 'string'],
            'event_date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'registration_deadline' => ['required', 'date', 'after_or_equal:today', 'before_or_equal:event_date'],
            'banner_image_upload' => [blank($event?->banner_image) ? 'required' : 'nullable', 'image', 'max:4096'],
            'categories' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_array($value) && ! collect($value)->contains(fn ($row) => is_array($row) && ($row['status'] ?? null) === 'open')) {
                    $fail('Add at least one open category before submitting for review.');
                }
            }],
            'categories.*.slot_limit' => ['required', 'integer', 'min:1'],
        ];
    }

    private function validateSubmissionMaps(array $data, bool $submit, ?Event $event = null): void
    {
        if (! $submit) {
            return;
        }

        $saved = $event ? $event->categories()->get()->keyBy('id') : collect();
        $requirements = app(EventSubmissionRequirements::class);
        $errors = [];
        foreach ($data['categories'] ?? [] as $index => $row) {
            // Existing image/route values come only from this owned event, not
            // from client-supplied image paths or another event's category ID.
            $category = $saved->get($row['id'] ?? null);
            $image = ($row['checkpoint_map_image_upload'] ?? null) instanceof UploadedFile
                || filled($category?->checkpoint_map_image);
            $course = array_key_exists('course_map', $row) ? $row['course_map'] : $category?->course_map;
            if (! $image && ! $requirements->hasDrawnMap($course)) {
                $errors["categories.{$index}.course_map"] = 'Upload a map image or save a reviewed route for this category.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function validateSubmissionStart(array $data, bool $submit): void
    {
        if ($submit && Carbon::parse($data['event_date'].' '.$data['start_time'], config('app.timezone'))->lte(now())) {
            throw ValidationException::withMessages(['start_time' => 'Choose an upcoming event start before submitting for review.']);
        }
    }

    private function submitSavedSetup(Event $event, User $user): Event
    {
        $paid = $event->categories()->where('status', 'open')->where('price_cents', '>', 0)->get();
        if ($paid->isNotEmpty() && ! $event->hasUsablePaymentOptions($paid)) {
            throw ValidationException::withMessages(['payment_choices' => 'Select at least one enabled payment option for paid open categories.']);
        }

        return app(EventReviewWorkflow::class)->transition($event, $user, 'submit', $event->review_version);
    }

    private function storeSetupUpload(UploadedFile $upload, string $directory): string
    {
        $disk = Storage::disk('public');
        $path = $upload->store($directory, 'public');
        if (! $path) {
            throw new \RuntimeException('The event image could not be stored.');
        }
        // Also covers a later review failure or rollback of the ownership lock.
        DB::afterRollBack(fn () => $disk->delete($path));

        return $path;
    }

    private function typeDetailValidationRules(Request $request, ?Event $event = null): array
    {
        $submit = $request->input('intent') === 'submit';
        if (! $request->has('type_details') && ! $submit) {
            return [];
        }

        $interestType = $request->input('interest_type');
        if (! is_string($interestType)) {
            return [];
        }
        $schema = Event::typeDetailSchema($interestType);
        $rules = [
            'type_details' => ['required', 'array'],
            "type_details.{$interestType}" => ['required', 'array'],
        ];

        foreach ($schema as $key => $definition) {
            if (($definition['category_owned'] ?? false)
                && ! $request->has("type_details.{$interestType}.{$key}")) {
                continue;
            }

            $fieldRules = $definition['rules'] ?? ['nullable'];
            if ($submit && ($definition['required_for_publication'] ?? false)) {
                $fieldRules = ['required', ...array_diff($fieldRules, ['nullable', 'required'])];
            }

            if (($definition['type'] ?? null) === 'select' && isset($definition['options'])) {
                $fieldRules[] = Rule::in($definition['options']);
            }

            if (($definition['type'] ?? null) === 'duration') {
                $fieldRules[] = function (string $attribute, mixed $value, \Closure $fail) use ($event, $interestType, $key): void {
                    if ($value === CutoffDuration::CUSTOM || CutoffDuration::parse($value) !== null) {
                        return;
                    }
                    // Keep historical free-text durations until an admin explicitly replaces them.
                    if ($event && $event->interest_type === $interestType && $value === data_get($event->type_details, $key)) {
                        return;
                    }
                    $fail('Choose a cut-off duration or use Custom to enter hours and minutes.');
                };
            }

            $rules["type_details.{$interestType}.{$key}"] = $fieldRules;

            if (($definition['type'] ?? null) === 'duration'
                && $request->input("type_details.{$interestType}.{$key}") === CutoffDuration::CUSTOM) {
                $rules["type_details.{$interestType}.{$key}_hours"] = ['required', 'integer', 'min:0', 'max:1000000'];
                $minimumMinutes = $request->integer("type_details.{$interestType}.{$key}_hours") === 0 ? 1 : 0;
                $rules["type_details.{$interestType}.{$key}_minutes"] = ['required', 'integer', 'min:'.$minimumMinutes, 'max:59'];
            }
        }

        return $rules;
    }

    private function normalizeTypeDetails(array &$validated, Request $request, ?Event $event = null): void
    {
        if (! $request->has('type_details')) {
            if ($event && $event->interest_type !== ($validated['interest_type'] ?? null)) {
                $validated['type_details'] = collect(Event::typeDetailSchema($validated['interest_type'] ?? null))
                    ->mapWithKeys(fn (array $definition, string $key) => [
                        $key => ($definition['type'] ?? null) === 'boolean' ? false : null,
                    ])
                    ->all();
            } else {
                unset($validated['type_details']);
            }

            return;
        }

        $interestType = $validated['interest_type'];
        $schema = Event::typeDetailSchema($interestType);
        $submitted = data_get($validated, "type_details.{$interestType}", []);
        $details = [];

        foreach ($schema as $key => $definition) {
            if (($definition['category_owned'] ?? false)
                && ! array_key_exists($key, $submitted)) {
                if ($event
                    && $event->interest_type === $interestType
                    && array_key_exists($key, $event->type_details ?? [])) {
                    $details[$key] = $event->type_details[$key];
                }

                continue;
            }

            $value = $submitted[$key] ?? null;
            if (($definition['type'] ?? null) === 'duration' && $value === CutoffDuration::CUSTOM) {
                $value = CutoffDuration::format((int) $submitted[$key.'_hours'], (int) $submitted[$key.'_minutes']);
            }
            $details[$key] = ($definition['type'] ?? null) === 'boolean'
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : $value;
        }

        $validated['type_details'] = $details;
    }

    private function categoryTypes(): array
    {
        return [
            'open' => 'Open',
            'male' => 'Male',
            'female' => 'Female',
            'elite' => 'Elite',
            'beginner' => 'Beginner',
            'kids' => 'Kids',
            'senior' => 'Senior',
            'group' => 'Group',
            'custom' => 'Custom',
        ];
    }

    private function distanceOptions(): array
    {
        return [
            '1' => '1',
            '3' => '3',
            '5' => '5',
            '10' => '10',
            '21' => '21',
            '42' => '42',
            'custom' => 'Custom',
        ];
    }

    private function usesSegmentedCategoryDistances(mixed $eventType): bool
    {
        return in_array($eventType, ['Triathlon', 'Duathlon'], true);
    }

    private function categoryTypeDetailValidationRules(mixed $eventType): array
    {
        if (! is_string($eventType)) {
            return [];
        }

        $schema = config("conquer.event_category_type_details.{$eventType}", []);

        if ($schema === []) {
            return [];
        }

        $rules = ['categories.*.type_details' => ['required', 'array']];

        foreach ($schema as $key => $definition) {
            $fieldRules = $definition['rules'];

            if (($definition['type'] ?? null) === 'select' && isset($definition['options'])) {
                $fieldRules[] = Rule::in($definition['options']);
            }

            $rules["categories.*.type_details.{$key}"] = $fieldRules;
        }

        return $rules;
    }

    private function normalizedCategoryTypeDetails(?string $eventType, mixed $details): array
    {
        if (! is_array($details)) {
            return [];
        }

        return collect(config("conquer.event_category_type_details.{$eventType}", []))
            ->mapWithKeys(fn (array $definition, string $key) => [$key => $details[$key] ?? null])
            ->filter(fn ($value) => filled($value))
            ->all();
    }

    private function filledPaymentMethodRows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return collect($rows)
            ->filter(fn ($row) => is_array($row) && filled($row['provider'] ?? null))
            ->values()
            ->all();
    }

    private function paymentMethodSetupErrors(array $rows): array
    {
        $errors = [];

        foreach ($rows as $index => $row) {
            if (($row['provider'] ?? null) === 'PayMongo') {
                continue;
            }

            if (blank($row['account_name'] ?? null)) {
                $errors["payment_methods.{$index}.account_name"] = 'Enter the account name for this payment option.';
            }

            if (blank($row['account_number'] ?? null) && blank($row['instructions'] ?? null)) {
                $errors["payment_methods.{$index}.account_number"] = 'Enter an account number or clear payment instructions.';
            }
        }

        return $errors;
    }

    private function syncPaymentMethods(Event $event, array $rows): void
    {
        $event->paymentMethods()->delete();

        foreach (array_values($rows) as $index => $row) {
            $event->paymentMethods()->create([
                'provider' => $row['provider'],
                'account_name' => $row['provider'] === 'PayMongo' ? null : ($row['account_name'] ?? null),
                'account_number' => $row['provider'] === 'PayMongo' ? null : ($row['account_number'] ?? null),
                'instructions' => $row['instructions'] ?? null,
                'is_enabled' => filter_var($row['is_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'sort_order' => $index,
            ]);
        }

        $event->forceFill(['payment_setup_needs_review' => false])->save();
        $event->unsetRelation('paymentMethods');
    }

    private function filledCategoryRows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return collect($rows)
            ->filter(fn ($row) => is_array($row) && $this->categoryRowHasIntent($row))
            ->values()
            ->all();
    }

    private function categoryRowHasIntent(array $row): bool
    {
        if (collect($row['type_details'] ?? [])->contains(fn ($value) => filled($value))) {
            return true;
        }

        foreach (['category_type', 'custom_category_name', 'distance_option', 'custom_distance_km', 'description', 'qualification_notes', 'course_map', 'group_min_members', 'group_max_members', 'slot_limit', 'payment_provider', 'payment_account_name', 'payment_account_number', 'payment_instructions'] as $field) {
            if (filled($row[$field] ?? null)) {
                return true;
            }
        }

        return (float) ($row['price_amount'] ?? 0) > 0;
    }

    private function categoryRowsWithScheduleDates(array $rows, mixed $eventStartDate): array
    {
        $eventStartDate = is_string($eventStartDate) ? $eventStartDate : null;

        return collect($rows)
            ->map(function (array $row) use ($eventStartDate) {
                $row['participation_mode'] = ($row['category_type'] ?? null) === 'group'
                    ? Category::PARTICIPATION_GROUP
                    : Category::PARTICIPATION_INDIVIDUAL;
                $row['scheduled_start_date'] ??= $eventStartDate;
                $row['scheduled_end_date'] ??= $row['scheduled_start_date'] ?? $eventStartDate;
                $row['distance_unit'] ??= Category::DISTANCE_UNIT_KILOMETERS;

                return $row;
            })
            ->all();
    }

    private function createCategoriesForEvent(Event $event, array $rows): void
    {
        $storedCheckpointMaps = [];

        try {
            foreach ($rows as $row) {
                $typeDetails = $this->normalizedCategoryTypeDetails($event->interest_type, $row['type_details'] ?? []);
                $distanceUnit = $this->usesSegmentedCategoryDistances($event->interest_type)
                    ? Category::DISTANCE_UNIT_KILOMETERS
                    : ($row['distance_unit'] ?? Category::DISTANCE_UNIT_KILOMETERS);
                $distanceKm = Category::distanceFromTypeDetails($event->interest_type, $typeDetails)
                    ?? $this->distanceValue($row);
                $checkpointMapPath = null;

                if (($row['checkpoint_map_image_upload'] ?? null) instanceof UploadedFile) {
                    $checkpointMapPath = $this->storeSetupUpload($row['checkpoint_map_image_upload'], 'categories/checkpoint-maps');
                    $storedCheckpointMaps[] = $checkpointMapPath;
                }

                $event->categories()->create([
                    'name' => $this->nameWithDistance($this->categoryTypeName($row), $distanceKm, $distanceUnit),
                    'distance_km' => $distanceKm,
                    'distance_unit' => $distanceUnit,
                    'type_details' => $typeDetails ?: null,
                    'description' => $row['description'] ?? null,
                    'qualification_notes' => $row['qualification_notes'] ?? null,
                    'participation_mode' => $row['participation_mode'] ?? Category::PARTICIPATION_INDIVIDUAL,
                    'group_min_members' => ($row['participation_mode'] ?? null) === Category::PARTICIPATION_GROUP ? ($row['group_min_members'] ?? null) : null,
                    'group_max_members' => ($row['participation_mode'] ?? null) === Category::PARTICIPATION_GROUP ? ($row['group_max_members'] ?? null) : null,
                    'requires_medical_certificate' => filter_var(
                        $row['requires_medical_certificate'] ?? false,
                        FILTER_VALIDATE_BOOLEAN
                    ),
                    'checkpoint_map_image' => $checkpointMapPath,
                    'course_map' => CategoryCourseMap::normalize($row['course_map'] ?? null),
                    'slot_limit' => $row['slot_limit'] ?? null,
                    'price_cents' => (int) round((float) ($row['price_amount'] ?? 0) * 100),
                    'price_currency' => strtoupper($row['price_currency'] ?? 'PHP'),
                    'payment_provider' => $row['payment_provider'] ?? null,
                    'payment_account_name' => $row['payment_account_name'] ?? null,
                    'payment_account_number' => $row['payment_account_number'] ?? null,
                    'payment_instructions' => $row['payment_instructions'] ?? null,
                    'status' => $row['status'] ?? 'open',
                    'scheduled_start_date' => $row['scheduled_start_date'],
                    'scheduled_start_time' => $row['scheduled_start_time'],
                    'scheduled_end_date' => $row['scheduled_end_date'],
                    'scheduled_end_time' => $row['scheduled_end_time'],
                ]);
            }
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedCheckpointMaps);

            throw $exception;
        }
    }

    private function updateOrCreateCategoriesForEvent(Event $event, array $rows): void
    {
        $newRows = [];

        foreach ($rows as $row) {
            if (blank($row['id'] ?? null)) {
                $newRows[] = $row;

                continue;
            }

            $category = $event->categories()->findOrFail((int) $row['id']);
            $categoryInUse = $category->registrations()->exists() || $category->raceResults()->exists();
            $typeDetails = $this->normalizedCategoryTypeDetails($event->interest_type, $row['type_details'] ?? []);
            $distanceUnit = $this->usesSegmentedCategoryDistances($event->interest_type)
                ? Category::DISTANCE_UNIT_KILOMETERS
                : ($row['distance_unit'] ?? Category::DISTANCE_UNIT_KILOMETERS);
            $distanceKm = Category::distanceFromTypeDetails($event->interest_type, $typeDetails)
                ?? $this->distanceValue($row);

            $attributes = [
                ...(array_key_exists('course_map', $row) ? [
                    'course_map' => CategoryCourseMap::normalize($row['course_map']),
                ] : []),
                'name' => $this->nameWithDistance($this->categoryTypeName($row), $distanceKm, $distanceUnit),
                'distance_km' => $distanceKm,
                'distance_unit' => $distanceUnit,
                'type_details' => $typeDetails ?: null,
                'description' => $row['description'] ?? null,
                'qualification_notes' => $row['qualification_notes'] ?? null,
                'participation_mode' => $row['participation_mode'] ?? Category::PARTICIPATION_INDIVIDUAL,
                'group_min_members' => ($row['participation_mode'] ?? null) === Category::PARTICIPATION_GROUP ? ($row['group_min_members'] ?? null) : null,
                'group_max_members' => ($row['participation_mode'] ?? null) === Category::PARTICIPATION_GROUP ? ($row['group_max_members'] ?? null) : null,
                'requires_medical_certificate' => filter_var(
                    $row['requires_medical_certificate'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                ),
                'slot_limit' => $row['slot_limit'] ?? null,
                'price_cents' => (int) round((float) ($row['price_amount'] ?? 0) * 100),
                'price_currency' => strtoupper($row['price_currency'] ?? 'PHP'),
                'payment_provider' => $row['payment_provider'] ?? null,
                'payment_account_name' => $row['payment_account_name'] ?? null,
                'payment_account_number' => $row['payment_account_number'] ?? null,
                'payment_instructions' => $row['payment_instructions'] ?? null,
                'status' => $row['status'] ?? 'open',
                'scheduled_start_date' => $row['scheduled_start_date'],
                'scheduled_start_time' => $row['scheduled_start_time'],
                'scheduled_end_date' => $row['scheduled_end_date'],
                'scheduled_end_time' => $row['scheduled_end_time'],
            ];

            if ($categoryInUse) {
                $mutableTypeDetailKeys = collect(config("conquer.event_category_type_details.{$event->interest_type}", []))
                    ->reject(fn (array $definition) => $definition['locked_when_in_use'] ?? false)
                    ->keys();

                $attributes['name'] = $category->name;
                $attributes['distance_km'] = $category->distance_km;
                $attributes['distance_unit'] = $category->distance_unit;
                $attributes['requires_medical_certificate'] = $category->requiresMedicalCertificate();
                $attributes['participation_mode'] = $category->participation_mode;
                $attributes['group_min_members'] = $category->group_min_members;
                $attributes['group_max_members'] = $category->group_max_members;
                $attributes['type_details'] = [
                    ...(is_array($category->type_details) ? $category->type_details : []),
                    ...collect($typeDetails)->only($mutableTypeDetailKeys)->all(),
                ];
            }

            if ($category->started_at) {
                foreach (['scheduled_start_date', 'scheduled_start_time', 'scheduled_end_date', 'scheduled_end_time'] as $scheduleField) {
                    unset($attributes[$scheduleField]);
                }
            }

            if (($row['checkpoint_map_image_upload'] ?? null) instanceof UploadedFile) {
                $attributes['checkpoint_map_image'] = $this->storeSetupUpload($row['checkpoint_map_image_upload'], 'categories/checkpoint-maps');
            }

            $category->update($attributes);
        }

        $this->createCategoriesForEvent($event, $newRows);
    }

    private function categoryRowForEditing(Category $category): array
    {
        $categoryType = $this->categoryTypeFromName($category);
        // Match the form's 0.01 step without changing the stored kilometer value.
        $displayDistance = round($category->displayDistance(), 2);
        $distanceOption = $this->distanceOptionFromValue($displayDistance);

        return [
            'id' => $category->id,
            'category_type' => $categoryType['key'],
            'custom_category_name' => $categoryType['custom'],
            'distance_option' => $distanceOption,
            'custom_distance_km' => $distanceOption === 'custom' ? $displayDistance : null,
            'distance_unit' => $category->distance_unit ?? Category::DISTANCE_UNIT_KILOMETERS,
            'type_details' => $category->resolvedTypeDetails(),
            'scheduled_start_date' => ($category->scheduled_start_date ?? $category->event?->event_date)?->format('Y-m-d'),
            'scheduled_start_time' => $category->scheduled_start_time?->format('H:i') ?? $category->event?->start_time?->format('H:i'),
            'scheduled_end_date' => ($category->scheduled_end_date ?? $category->scheduled_start_date ?? $category->event?->event_date)?->format('Y-m-d'),
            'scheduled_end_time' => $category->scheduled_end_time?->format('H:i') ?? $category->event?->end_time?->format('H:i'),
            'slot_limit' => $category->slot_limit,
            'price_amount' => number_format(($category->price_cents ?? 0) / 100, 2, '.', ''),
            'price_currency' => $category->price_currency ?? 'PHP',
            'payment_provider' => $category->payment_provider,
            'payment_account_name' => $category->payment_account_name,
            'payment_account_number' => $category->payment_account_number,
            'payment_instructions' => $category->payment_instructions,
            'status' => $category->status,
            'description' => $category->description,
            'qualification_notes' => $category->qualification_notes,
            'participation_mode' => $category->participation_mode ?? Category::PARTICIPATION_INDIVIDUAL,
            'group_min_members' => $category->group_min_members,
            'group_max_members' => $category->group_max_members,
            'requires_medical_certificate' => $category->requiresMedicalCertificate(),
            'checkpoint_map_image' => $category->checkpoint_map_image,
            'course_map' => $category->course_map,
        ];
    }

    /** @return array{key: string, custom: ?string} */
    private function categoryTypeFromName(Category $category): array
    {
        $distanceLabel = $this->distanceLabel((float) $category->distance_km, $category->distance_unit) ?? '';
        $typeName = trim(preg_replace('/^'.preg_quote($distanceLabel, '/').'\s*/i', '', $category->name));
        $matchedKey = collect($this->categoryTypes())
            ->filter(fn (string $label, string $key) => $key !== 'custom' && strtolower($label) === strtolower($typeName))
            ->keys()
            ->first();

        return [
            'key' => $matchedKey ?: 'custom',
            'custom' => $matchedKey ? null : $typeName,
        ];
    }

    private function distanceOptionFromValue(float $distanceKm): string
    {
        $distance = rtrim(rtrim(number_format($distanceKm, 2, '.', ''), '0'), '.');

        return array_key_exists($distance, $this->distanceOptions()) ? $distance : 'custom';
    }

    private function categorySetupErrors(array $rows, array $eventSchedule): array
    {
        $errors = [];

        foreach ($rows as $index => $row) {
            $number = $index + 1;

            if (($row['category_type'] ?? null) === 'custom' && blank($row['custom_category_name'] ?? null)) {
                $errors["categories.{$index}.custom_category_name"] = "Category {$number}: enter a custom category type.";
            }

            if (! $this->usesSegmentedCategoryDistances($eventSchedule['interest_type'] ?? null)
                && ($row['distance_option'] ?? null) === 'custom'
                && blank($row['custom_distance_km'] ?? null)) {
                $errors["categories.{$index}.custom_distance_km"] = "Category {$number}: enter a custom distance.";
            }

            if (($row['participation_mode'] ?? Category::PARTICIPATION_INDIVIDUAL) === Category::PARTICIPATION_GROUP) {
                $minimum = (int) ($row['group_min_members'] ?? 0);
                $maximum = (int) ($row['group_max_members'] ?? 0);

                if ($maximum < $minimum) {
                    $errors["categories.{$index}.group_max_members"] = "Category {$number}: maximum group members must be greater than or equal to the minimum.";
                }

                if (filled($row['slot_limit'] ?? null) && (int) $row['slot_limit'] < $minimum) {
                    $errors["categories.{$index}.slot_limit"] = "Category {$number}: the slot limit cannot be lower than the minimum group size.";
                }
            }

            $scheduleError = $this->scheduleWindowError(
                $row['scheduled_start_date'] ?? null,
                $row['scheduled_start_time'] ?? null,
                $row['scheduled_end_date'] ?? null,
                $row['scheduled_end_time'] ?? null,
                $eventSchedule['event_date'] ?? null,
                $eventSchedule['start_time'] ?? null,
                $eventSchedule['event_end_date'] ?? null,
                $eventSchedule['end_time'] ?? null
            );

            if ($scheduleError) {
                $errors["categories.{$index}.{$scheduleError['field']}"] = "Category {$number}: {$scheduleError['message']}";
            }

        }

        return $errors;
    }

    private function existingCategoryScheduleErrors(Event $event, array $eventSchedule): array
    {
        $event->loadMissing('categories');
        $submittedRows = collect($eventSchedule['categories'] ?? [])
            ->filter(fn (array $row) => filled($row['id'] ?? null))
            ->keyBy(fn (array $row) => (int) $row['id']);

        foreach ($event->categories as $category) {
            if (! $category->scheduledStartAt() && ! $category->scheduledEndAt()) {
                continue;
            }

            $submittedRow = $category->started_at ? null : $submittedRows->get($category->id);

            $scheduleError = $this->scheduleWindowError(
                $submittedRow['scheduled_start_date'] ?? $category->scheduled_start_date?->format('Y-m-d') ?? $event->event_date?->format('Y-m-d'),
                $submittedRow['scheduled_start_time'] ?? $category->scheduled_start_time?->format('H:i') ?? $event->start_time?->format('H:i'),
                $submittedRow['scheduled_end_date'] ?? $category->scheduled_end_date?->format('Y-m-d') ?? $category->scheduled_start_date?->format('Y-m-d') ?? $event->event_date?->format('Y-m-d'),
                $submittedRow['scheduled_end_time'] ?? $category->scheduled_end_time?->format('H:i') ?? $event->end_time?->format('H:i'),
                $eventSchedule['event_date'] ?? null,
                $eventSchedule['start_time'] ?? null,
                $eventSchedule['event_end_date'] ?? null,
                $eventSchedule['end_time'] ?? null
            );

            if ($scheduleError) {
                $eventField = $scheduleError['field'] === 'scheduled_start_time'
                    ? 'start_time'
                    : 'end_time';

                return [$eventField => "The updated event schedule would place {$category->name} outside the event date range."];
            }
        }

        return [];
    }

    private function eventScheduleErrors(array $data): array
    {
        if (empty($data['start_time']) || empty($data['end_time'])) {
            return [];
        }

        $startAt = Carbon::parse($data['event_date'].' '.$data['start_time'], config('app.timezone'));
        $endAt = Carbon::parse($data['event_end_date'].' '.$data['end_time'], config('app.timezone'));

        return $endAt->lte($startAt)
            ? ['end_time' => 'The event end date and time must be after the event start date and time.']
            : [];
    }

    private function managerAvailabilityErrors(array $data, ?int $exceptEventId = null): array
    {
        $managerId = $data['manager_id'] ?? null;

        if (! $managerId) {
            return [];
        }

        $conflict = $this->managerAvailability->conflictingEvent((int) $managerId, $data, $exceptEventId);

        return $conflict
            ? ['manager_id' => $this->managerAvailability->conflictMessage($conflict)]
            : [];
    }

    private function managerSchedules(array $managerIds, ?int $exceptEventId = null): array
    {
        if ($managerIds === []) {
            return [];
        }

        return Event::query()
            ->whereIn('manager_id', $managerIds)
            ->whereNull('revision_of_id')
            ->where('status', '!=', 'cancelled')
            ->when($exceptEventId, fn ($query) => $query->whereKeyNot($exceptEventId))
            ->orderBy('event_date')
            ->orderBy('start_time')
            ->get(['id', 'manager_id', 'title', 'event_date', 'event_end_date', 'start_time', 'end_time'])
            ->groupBy('manager_id')
            ->map(fn ($events) => $events->map(fn (Event $event) => [
                'id' => $event->id,
                'title' => $event->title,
                'event_date' => $event->event_date?->format('Y-m-d'),
                'event_end_date' => $event->event_end_date?->format('Y-m-d') ?? $event->event_date?->format('Y-m-d'),
                'start_time' => $event->start_time?->format('H:i:s'),
                'end_time' => $event->end_time?->format('H:i:s'),
            ])->values()->all())
            ->all();
    }

    /** @return array{field: string, message: string}|null */
    private function scheduleWindowError(
        ?string $startDate,
        ?string $startTime,
        ?string $endDate,
        ?string $endTime,
        ?string $eventStartDate,
        ?string $eventStartTime,
        ?string $eventEndDate,
        ?string $eventEndTime
    ): ?array {
        if (! $startDate || ! $startTime || ! $endDate || ! $endTime || ! $eventStartDate || ! $eventEndDate) {
            return null;
        }

        $timezone = config('app.timezone');
        $startAt = Carbon::parse("{$startDate} {$startTime}", $timezone);
        $endAt = Carbon::parse("{$endDate} {$endTime}", $timezone);
        $eventStartsAt = Carbon::parse($eventStartDate.' '.($eventStartTime ?: '00:00'), $timezone);
        $eventEndsAt = Carbon::parse($eventEndDate.' '.($eventEndTime ?: '23:59:59'), $timezone);

        if ($startAt->lt($eventStartsAt)) {
            return ['field' => 'scheduled_start_time', 'message' => 'scheduled gun start cannot be before the event starts.'];
        }

        if ($startAt->gte($eventEndsAt)) {
            return ['field' => 'scheduled_start_time', 'message' => 'scheduled gun start must be before the event ends.'];
        }

        if ($endAt->lte($startAt)) {
            return ['field' => 'scheduled_end_time', 'message' => 'cutoff/end date and time must be after the scheduled gun start.'];
        }

        if ($endAt->gt($eventEndsAt)) {
            return ['field' => 'scheduled_end_time', 'message' => 'cutoff/end cannot be after the event ends.'];
        }

        return null;
    }

    private function categoryTypeName(array $data): string
    {
        if ($data['category_type'] === 'custom') {
            return trim($data['custom_category_name']);
        }

        return $this->categoryTypes()[$data['category_type']];
    }

    private function distanceValue(array $data): float
    {
        $distance = $data['distance_option'] === 'custom'
            ? (float) $data['custom_distance_km']
            : (float) $data['distance_option'];

        return Category::toKilometers(
            $distance,
            $data['distance_unit'] ?? Category::DISTANCE_UNIT_KILOMETERS
        );
    }

    private function nameWithDistance(string $name, float $distanceKm, ?string $unit = null): string
    {
        $name = trim($name);
        $distanceLabel = $this->distanceLabel($distanceKm, $unit);

        if ($distanceLabel === null || str_contains(strtolower($name), strtolower($distanceLabel))) {
            return $name;
        }

        return trim($distanceLabel.' '.$name);
    }

    private function distanceLabel(float $distanceKm, ?string $unit = null): ?string
    {
        if ($distanceKm <= 0) {
            return null;
        }

        $distance = Category::fromKilometers($distanceKm, $unit);
        $distance = rtrim(rtrim(number_format($distance, 2, '.', ''), '0'), '.');

        return $unit === Category::DISTANCE_UNIT_MILES
            ? $distance.'mi'
            : $distance.'K';
    }

    private function completePastUpcomingEvents(User $user): void
    {
        Event::query()
            ->when($user->managesAssignedEventsOnly(), function ($query) use ($user) {
                $query->where('manager_id', $user->id);
            })
            ->where('status', 'upcoming')
            ->where(function ($query) {
                $query->whereDate('event_end_date', '<', today())
                    ->orWhere(function ($legacyQuery) {
                        $legacyQuery->whereNull('event_end_date')
                            ->whereDate('event_date', '<', today());
                    });
            })
            ->update([
                'status' => 'completed',
                'updated_at' => now(),
            ]);
    }
}
