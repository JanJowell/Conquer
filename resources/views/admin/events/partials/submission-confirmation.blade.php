@php($isReviewRevision = filled($event?->revision_of_id))

<dialog data-event-review-confirmation aria-modal="true" aria-labelledby="event-review-confirmation-title" aria-describedby="event-review-confirmation-description"
    class="event-review-confirmation">
    <div class="event-review-confirmation-heading">
        <span class="event-review-confirmation-icon" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                <path d="m21 3-7 18-4-7-7-4L21 3Z" />
                <path d="m10 14 5-5" />
            </svg>
        </span>
        <h2 id="event-review-confirmation-title">
            {{ $isReviewRevision ? 'Submit changes for review?' : 'Submit event for review?' }}
        </h2>
    </div>
    <section data-event-review-summary aria-label="Event summary" class="event-review-confirmation-summary">
        <p data-event-review-summary-title class="event-review-confirmation-event-name">{{ old('title', $event?->title) ?: 'Your event' }}</p>
        <dl class="event-review-confirmation-schedule">
            <div>
                <dt>Starts</dt>
                <dd data-event-review-summary-start>Not set</dd>
            </div>
            <div>
                <dt>Ends</dt>
                <dd data-event-review-summary-end>Not set</dd>
            </div>
        </dl>
        <p class="event-review-confirmation-timezone">Times follow {{ config('app.timezone') }}.</p>
    </section>
    <div id="event-review-confirmation-description" class="event-review-confirmation-description">
        <p>{{ $isReviewRevision ? 'Your proposed changes will be sent to Admin for review.' : 'Your event will be sent to Admin for review.' }} Editing will be locked while it is pending unless you withdraw the submission.</p>
        <p>{{ $event?->isReactivationDraft() ? 'The original event stays Cancelled and closed until Admin approves reactivation.' : ($isReviewRevision ? 'The currently published event will stay unchanged until Admin approves these changes.' : 'The event will only be published after Admin approval.') }}</p>
    </div>
    <div class="event-review-confirmation-actions">
        <button type="button" data-event-review-cancel autofocus
            class="event-review-confirmation-back">
            Go back
        </button>
        <button type="button" data-event-review-confirm
            class="event-review-confirmation-submit">
            Submit for review
        </button>
    </div>
</dialog>
