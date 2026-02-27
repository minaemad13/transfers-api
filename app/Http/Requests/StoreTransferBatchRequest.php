<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

/**
 * Class StoreTransferBatchRequest
 *
 * Validates incoming batch payloads for transfer events.
 * Ensures data integrity, correct formatting, and logs validation outcomes.
 */
class StoreTransferBatchRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        // Set to true assuming API authentication/authorization is handled via middleware
        return true;
    }

    /**
     * Prepare the data for validation.
     * * This runs BEFORE the rules are checked. It is the perfect place
     * to sanitize inputs, such as forcing the status to lowercase.
     *
     * @return void
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('events') && is_array($this->events)) {
            $events = $this->events;
            
            foreach ($events as &$event) {
                if (isset($event['status'])) {
                    // Standardize the status to lowercase before it hits the database
                    $event['status'] = strtolower($event['status']);
                }
            }
            
            $this->merge(['events' => $events]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'events'               => ['required', 'array'],
            'events.*.event_id'    => ['required', 'string'],
            'events.*.station_id'  => ['required', 'string'],
            'events.*.amount'      => ['required', 'numeric', 'min:0'],
            'events.*.status'      => ['required', 'string'],
            'events.*.created_at'  => ['required', 'date_format:Y-m-d\TH:i:s\Z', 'before_or_equal:now'],
        ];
    }

    /**
     * Handle a successfully passed validation attempt.
     *
     * @return void
     */
    protected function passedValidation(): void
    {
        Log::info("Transfer batch payload validated successfully", [
            'event_count' => count($this->input('events', []))
        ]);
    }

    /**
     * Handle a failed validation attempt.
     * * Logs the specific validation errors before throwing the standard exception
     * so you have a record of bad payloads without breaking Laravel's default flow.
     *
     * @param Validator $validator
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        Log::warning("Transfer batch validation failed", [
            'errors' => $validator->errors()->toArray(),
            // Uncomment the line below if you also want to log the exact bad payload sent by the client
            // 'payload' => $this->all() 
        ]);

        // Continue throwing the default Laravel validation exception
        parent::failedValidation($validator);
    }
}