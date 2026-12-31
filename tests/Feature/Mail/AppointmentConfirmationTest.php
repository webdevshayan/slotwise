<?php

use App\Events\AppointmentBooked;
use App\Mail\AppointmentConfirmed;
use App\Mail\BookingInviteData;
use App\Mail\CalendarInvite;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Service;
use App\Models\Staff;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Attachment;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/**
 * M8 gate (contracts/booking.md ".ics email-on-book contract"): one queued
 * invite per committed book/reschedule with attachment MIME, stable UID, and
 * UTC times. Event dispatch → queued mail is exercised end-to-end (no event
 * faking) to also prove the listener discovery binding.
 */
function bookedAppointmentFixture(Tenant $tenant, array $serviceOverrides = []): Appointment
{
    $service = Service::factory()->for($tenant)->create(array_merge([
        'name' => 'Deep Tissue Massage',
        'duration_min' => 60,
    ], $serviceOverrides));
    $staff = Staff::factory()->for($tenant)->create(['title' => 'Ada Quinn']);
    $client = Client::factory()->for($tenant)->create(['email' => 'client@example.test']);

    return Appointment::factory()->for($tenant)->for($service)->for($staff, 'staff')->for($client)->create();
}

beforeEach(function (): void {
    // Fixed names: escaping in assertions must be predictable.
    $this->tenant = Tenant::factory()->create(['name' => 'Bloom and Wire Salon']);
    $this->owner = User::factory()->for($this->tenant)->owner()->create(['name' => 'Ada Quinn']);
    // The listener runs inside a committed booking request, where
    // SetTenantContext has already resolved the tenant (contracts/tenancy.md).
    TenantContext::set($this->tenant->id);
    Mail::fake();
});

afterEach(function (): void {
    TenantContext::forget(); // static state must not leak between tests
});

test('dispatching AppointmentBooked queues exactly one invite to the client', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);

    AppointmentBooked::dispatch($appointment);

    Mail::assertQueued(AppointmentConfirmed::class, 1);
    Mail::assertQueued(fn (AppointmentConfirmed $mail): bool => $mail->hasTo('client@example.test')
        && $mail instanceof ShouldQueue);
});

test('the queued invite carries a text/calendar REQUEST attachment named invite.ics', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);

    AppointmentBooked::dispatch($appointment);

    Mail::assertQueued(function (AppointmentConfirmed $mail): bool {
        $attachment = collect($mail->attachments())->first();

        expect($attachment)->toBeInstanceOf(Attachment::class)
            ->and($attachment->as)->toBe('invite.ics')
            ->and($attachment->mime)->toBe('text/calendar; method=REQUEST; charset=UTF-8');

        return true;
    });
});

test('the attached VEVENT carries UID, UTC times, summary, organizer and attendee', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);

    AppointmentBooked::dispatch($appointment);

    $ics = null;
    Mail::assertQueued(function (AppointmentConfirmed $mail) use (&$ics): bool {
        $ics = attachedIcs($mail);

        return true;
    });

    // Assert on unfolded text: RFC folding may split a property across lines.
    $unfolded = str_replace("\r\n ", '', (string) $ics);
    expect($unfolded)->toContain('BEGIN:VCALENDAR')
        ->toContain('METHOD:REQUEST')
        ->toContain('BEGIN:VEVENT')
        ->toContain('UID:appointment-'.$appointment->id.'@'.$this->tenant->slug)
        ->toContain('DTSTAMP:'.gmdate('Ymd', time()))
        ->toContain('DTSTART:'.$appointment->starts_at->copy()->utc()->format('Ymd\THis\Z'))
        ->toContain('DTEND:'.$appointment->ends_at->copy()->utc()->format('Ymd\THis\Z'))
        ->toContain('SUMMARY:Deep Tissue Massage')
        ->toContain('ORGANIZER;CN='.$this->tenant->name.':mailto:'.$this->owner->email)
        ->toContain(';ROLE=REQ-PARTICIPANT:mailto:client@example.test');
});

test('a reschedule re-send keeps the UID and carries the new times', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);
    $firstStart = $appointment->starts_at->copy()->utc()->format('Ymd\THis\Z');

    AppointmentBooked::dispatch($appointment);

    $newStart = $appointment->starts_at->copy()->addDays(3);
    $appointment->forceFill(['starts_at' => $newStart, 'ends_at' => $newStart->copy()->addMinutes(60)])->save();
    $secondStart = $appointment->starts_at->copy()->utc()->format('Ymd\THis\Z');

    AppointmentBooked::dispatch($appointment);

    $mails = [];
    Mail::assertQueued(function (AppointmentConfirmed $mail) use (&$mails): bool {
        $mails[] = attachedIcs($mail);

        return true;
    });

    expect(count($mails))->toBe(2)
        ->and($mails[0])->toContain('UID:appointment-'.$appointment->id.'@'.$this->tenant->slug)
        ->toContain('DTSTART:'.$firstStart)
        ->and($mails[1])->toContain('UID:appointment-'.$appointment->id.'@'.$this->tenant->slug)
        ->toContain('DTSTART:'.$secondStart)
        ->and($firstStart)->not->toBe($secondStart);
});

test('appointments without a client email never queue an invite', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);
    $appointment->client->forceFill(['email' => null])->save();

    AppointmentBooked::dispatch($appointment);

    Mail::assertNothingQueued();
});

test('ICS text values escape RFC 5545 special characters', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant, ['name' => 'Cut, Style; Deluxe "Edge"']);

    $ics = CalendarInvite::forInvite(BookingInviteData::fromAppointment($appointment));

    expect($ics)->toContain('SUMMARY:Cut\\, Style\\; Deluxe "Edge"');
});

test('ICS lines are folded to the RFC 5545 75-octet limit', function (): void {
    $longName = str_repeat('Meridian ', 15); // 135 characters
    $appointment = bookedAppointmentFixture($this->tenant, ['name' => $longName]);

    $ics = CalendarInvite::forInvite(BookingInviteData::fromAppointment($appointment));

    foreach (explode("\r\n", $ics) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }

    // Unfolded content must reconstruct the original value byte-for-byte.
    $unfolded = str_replace("\r\n ", '', $ics);
    expect($unfolded)->toContain($longName);
});

test('the event carries the appointment payload and its listener is discovered', function (): void {
    $appointment = bookedAppointmentFixture($this->tenant);

    expect((new AppointmentBooked($appointment))->appointment)->toBe($appointment)
        ->and(Event::hasListeners(AppointmentBooked::class))->toBeTrue();
});

/**
 * Pulls the raw attached ICS bytes out of a queued mailable by running the
 * attachment's data strategy (the same bytes the mailer would attach).
 */
function attachedIcs(AppointmentConfirmed $mail): string
{
    $attachment = collect($mail->attachments())->firstOrFail();
    $captured = null;

    $attachment->attachWith(
        fn (): string => throw new LogicException('Data attachments never take the path strategy.'),
        function (Closure $data) use (&$captured): string {
            return $captured = $data();
        },
    );

    expect($captured)->toBeString();

    return $captured;
}
