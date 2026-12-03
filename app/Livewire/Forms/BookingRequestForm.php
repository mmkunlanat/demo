<?php

namespace App\Livewire\Forms;

use App\Concerns\BookingRequestValidationRules;
use App\Contracts\BookingRequestStore;
use App\Contracts\StaffDirectory;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Form;

/**
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type BookingRequestAttributes from BookingRequestStore
 */
class BookingRequestForm extends Form
{
    use BookingRequestValidationRules;

    public string $travel_date = '';

    public string $departure_time = '';

    public ?string $return_time = null;

    public string $origin = '';

    public string $destination = '';

    public int|string|null $passengers = 1;

    public string $purpose = '';

    public ?string $notes = null;

    /**
     * Mission rows from the FM form. Left empty by forms that edit the single-trip fields only.
     *
     * @var list<array{id: string, detail: string, time: ?string, passengers: int|string|null, place: string}>
     */
    public array $stops = [];

    /**
     * The new request form also asks who the request is for, a contact number,
     * an optional preferred driver, and requires an end time. The edit form does not.
     */
    public bool $isNewRequestForm = false;

    public string $booking_date = '';

    public string $requester_name = '';

    public string $requester_department = '';

    public string $requester_phone = '';

    public ?string $preferred_driver = null;

    /**
     * Other departments the request concerns; they may read it. Only the booker's forms ask for them.
     *
     * @var list<string>
     */
    public array $related_departments = [];

    public bool $asksForRelatedDepartments = false;

    /**
     * Get the validation rules for the form.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        $rules = $this->stops === []
            ? $this->bookingRequestRules()
            : [...$this->bookingRequestRules(), ...$this->bookingStopRules()];

        if ($this->asksForRelatedDepartments) {
            $rules = [...$rules, ...$this->relatedDepartmentRules($this->departmentOptions())];
        }

        return $this->isNewRequestForm
            ? [...$rules, ...$this->newRequestRules($this->departmentOptions())]
            : $rules;
    }

    /**
     * Set up the new request form: one mission row and the requester prefilled from the account.
     */
    public function startNewRequest(User $requester): void
    {
        $this->isNewRequestForm = true;
        $this->asksForRelatedDepartments = true;
        $this->booking_date = Date::today()->toDateString();
        $this->requester_name = $requester->name;
        $this->requester_department = app(StaffDirectory::class)->departmentOf($requester) ?? '';
        $this->startStops();
    }

    /**
     * Departments a request can be made for: those in the staff directory.
     *
     * @return list<string>
     */
    public function departmentOptions(): array
    {
        $departments = [];

        foreach (app(StaffDirectory::class)->all() as $member) {
            if (filled($member['department'])) {
                $departments[$member['department']] = $member['department'];
            }
        }

        sort($departments);

        return $departments;
    }

    /**
     * Start the mission table with one empty row.
     */
    public function startStops(): void
    {
        $this->stops = [$this->emptyStop()];
    }

    /**
     * Add an empty mission row, up to the form's limit.
     */
    public function addStop(): bool
    {
        if (count($this->stops) >= self::MAX_BOOKING_STOPS) {
            return false;
        }

        $this->stops = [...$this->stops, $this->emptyStop()];

        return true;
    }

    /**
     * Remove one mission row, always keeping at least one.
     */
    public function removeStop(int $index): void
    {
        if (count($this->stops) <= 1 || ! array_key_exists($index, $this->stops)) {
            return;
        }

        $stops = $this->stops;
        unset($stops[$index]);

        $this->stops = array_values($stops);
        $this->resetErrorBag();
    }

    /**
     * Get the custom validation messages for the form.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return $this->bookingRequestMessages();
    }

    /**
     * Get the custom attribute names for validation messages.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return $this->bookingRequestAttributes();
    }

    /**
     * Fill the form from an existing booking request.
     *
     * @param  BookingRequest  $bookingRequest
     */
    public function fillFromBookingRequest(array $bookingRequest): void
    {
        $this->travel_date = $bookingRequest['travel_date'];
        $this->departure_time = $bookingRequest['departure_time'];
        $this->return_time = $bookingRequest['return_time'];
        $this->origin = $bookingRequest['origin'];
        $this->destination = $bookingRequest['destination'];
        $this->passengers = $bookingRequest['passengers'];
        $this->purpose = $bookingRequest['purpose'];
        $this->notes = $bookingRequest['notes'];

        $this->resetErrorBag();
    }

    /**
     * Fill the form from the booker's own request, including the related departments they may change.
     *
     * @param  BookingRequest  $bookingRequest
     */
    public function fillFromOwnBookingRequest(array $bookingRequest): void
    {
        $this->fillFromBookingRequest($bookingRequest);

        $this->asksForRelatedDepartments = true;
        $this->related_departments = $bookingRequest['related_departments'];
    }

    /**
     * Validate the form and return the trip details.
     *
     * @return BookingRequestAttributes
     */
    public function validatedTripDetails(): array
    {
        $this->mirrorFirstStop();

        $validated = $this->validate();
        $tripDetails = $this->tripDetailsFrom($validated);

        if ($this->stops !== []) {
            $tripDetails['stops'] = array_map(fn (array $stop): array => [
                'detail' => trim($stop['detail']),
                'time' => filled($stop['time'] ?? null) ? $stop['time'] : null,
                'passengers' => (int) $stop['passengers'],
                'place' => trim($stop['place']),
            ], array_values($validated['stops']));
        }

        if ($this->asksForRelatedDepartments) {
            $tripDetails['related_departments'] = array_values($validated['related_departments'] ?? []);
        }

        if ($this->isNewRequestForm) {
            $tripDetails['booking_date'] = $validated['booking_date'];
            $tripDetails['requester_name'] = trim($validated['requester_name']);
            $tripDetails['requester_department'] = $validated['requester_department'];
            $tripDetails['requester_phone'] = trim($validated['requester_phone']);
            $tripDetails['preferred_driver'] = filled($validated['preferred_driver'] ?? null) ? trim($validated['preferred_driver']) : null;
        }

        return $tripDetails;
    }

    /**
     * Copy the first mission row into purpose / destination and the largest head count into passengers,
     * so the single-trip rules (and the pages that read those fields) keep applying.
     */
    protected function mirrorFirstStop(): void
    {
        if ($this->stops === []) {
            return;
        }

        $firstStop = $this->stops[0];
        $headCounts = array_filter(
            array_map(fn (array $stop): mixed => $stop['passengers'], $this->stops),
            fn (mixed $count): bool => is_numeric($count),
        );

        $this->purpose = (string) $firstStop['detail'];
        $this->destination = (string) $firstStop['place'];
        $this->passengers = $headCounts === [] ? null : (int) max($headCounts);
    }

    /**
     * @return array{id: string, detail: string, time: ?string, passengers: int, place: string}
     */
    protected function emptyStop(): array
    {
        return ['id' => (string) Str::uuid(), 'detail' => '', 'time' => null, 'passengers' => 1, 'place' => ''];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return BookingRequestAttributes
     */
    protected function tripDetailsFrom(array $validated): array
    {
        return [
            'travel_date' => $validated['travel_date'],
            'departure_time' => $validated['departure_time'],
            'return_time' => $validated['return_time'] ?? null,
            'origin' => trim($validated['origin']),
            'destination' => trim($validated['destination']),
            'passengers' => (int) $validated['passengers'],
            'purpose' => trim($validated['purpose']),
            'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
        ];
    }
}
