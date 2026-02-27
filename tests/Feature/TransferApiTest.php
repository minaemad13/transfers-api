<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TransferApiTest extends TestCase
{
    // Automatically resets the database schema and data after each test
    use RefreshDatabase;

    private array $basePayload;

    /**
     * Set up the test environment before each test method runs.
     */
    protected function setUp(): void
    {
        parent::setUp();
        
        // Log the start of the test to easily trace application logs back to specific tests
        Log::info('--- STARTING TEST: ' . $this->name() . ' ---');
        
        // Define a reusable, valid payload to keep tests DRY (Don't Repeat Yourself)
        $this->basePayload = [
            'events' => [
                ['event_id' => 'evt_1', 'station_id' => 'S1', 'amount' => 100.50, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z'],
                ['event_id' => 'evt_2', 'station_id' => 'S1', 'amount' => 50.00, 'status' => 'declined', 'created_at' => '2026-02-19T10:05:00Z'],
            ]
        ];
    }

    // =========================================================================
    // SECTION 1: CORE REQUIREMENTS (1-5)
    // =========================================================================

    /**
     * Requirement 1: Verify that a standard batch insert correctly counts 
     * the number of inserted records and returns 0 duplicates.
     */
    public function test_1_batch_insert_returns_correct_inserted_and_duplicates()
    {
        // Act: Send the payload to the API
        $response = $this->postJson('/api/transfers', $this->basePayload);
        
        // Assert: Ensure a 200 OK status and exact expected counts
        $response->assertStatus(200)->assertJson(['inserted' => 2, 'duplicates' => 0]);
        $this->assertDatabaseCount('transfer_events', 2);
    }

    /**
     * Requirement 2: Verify that resending the exact same payload counts
     * as duplicates and does not alter the station's summary totals.
     */
    public function test_2_duplicate_event_does_not_change_totals()
    {
        // Arrange: Perform initial insert and capture the baseline summary
        $this->postJson('/api/transfers', $this->basePayload);
        $summaryBefore = $this->getJson('/api/stations/S1/summary')->json();

        // Act: Send the exact same payload again
        $response = $this->postJson('/api/transfers', $this->basePayload);
        
        // Assert: It should recognize 2 duplicates and 0 insertions
        $response->assertStatus(200)->assertJson(['inserted' => 0, 'duplicates' => 2]);

        // Assert: The summary totals must remain completely unchanged
        $summaryAfter = $this->getJson('/api/stations/S1/summary')->json();
        $this->assertEquals($summaryBefore, $summaryAfter);
    }

    /**
     * Requirement 3: Verify that events arriving out of chronological order 
     * are processed safely and still produce accurate mathematical totals.
     */
    public function test_3_out_of_order_arrival_still_produces_same_totals()
    {
        // Arrange & Act: Send a newer event first, then an older event second
        $this->postJson('/api/transfers', ['events' => [['event_id' => 'e_new', 'station_id' => 'S1', 'amount' => 200, 'status' => 'approved', 'created_at' => '2026-02-20T10:00:00Z']]]);
        $this->postJson('/api/transfers', ['events' => [['event_id' => 'e_old', 'station_id' => 'S1', 'amount' => 100, 'status' => 'approved', 'created_at' => '2026-02-18T10:00:00Z']]]);

        // Assert: The summary is calculated correctly regardless of insertion order
        $this->getJson('/api/stations/S1/summary')
             ->assertStatus(200)
             ->assertJson(['station_id' => 'S1', 'total_approved_amount' => 300, 'events_count' => 2]);
    }

    /**
     * Requirement 4: Verify that a single payload containing duplicate/overlapping 
     * IDs is safely collapsed, preventing double insertion.
     */
    public function test_4_concurrent_ingestion_of_same_ids_in_same_payload_does_not_double_count()
    {
        // Arrange: A payload with identical event IDs
        $overlappingPayload = [
            'events' => [
                ['event_id' => 'evt_100', 'station_id' => 'S1', 'amount' => 10, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z'],
                ['event_id' => 'evt_100', 'station_id' => 'S1', 'amount' => 10, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z'],
            ]
        ];

        // Act
        $response = $this->postJson('/api/transfers', $overlappingPayload);
        
        // Assert: One is inserted, the other is flagged as a duplicate
        $response->assertStatus(200)->assertJson(['inserted' => 1, 'duplicates' => 1]);
        $this->assertDatabaseCount('transfer_events', 1);
    }

    /**
     * Requirement 5: Verify that the summary endpoint strictly isolates 
     * totals and counts by the requested station_id.
     */
    public function test_5_summary_endpoint_correctness_per_station()
    {
        // Arrange: Insert events for S1, then insert an event for S2
        $this->postJson('/api/transfers', $this->basePayload);
        $this->postJson('/api/transfers', ['events' => [['event_id' => 'evt_3', 'station_id' => 'S2', 'amount' => 500, 'status' => 'approved', 'created_at' => '2026-02-19T11:00:00Z']]]);

        // Act & Assert: S1 should only show S1 totals
        $this->getJson('/api/stations/S1/summary')
             ->assertJson(['station_id' => 'S1', 'total_approved_amount' => 100.50, 'events_count' => 2]);
             
        // Act & Assert: S2 should only show S2 totals
        $this->getJson('/api/stations/S2/summary')
             ->assertJson(['station_id' => 'S2', 'total_approved_amount' => 500, 'events_count' => 1]);
    }

    // =========================================================================
    // SECTION 2: FAIL-FAST VALIDATION (6-10)
    // =========================================================================

    /**
     * [cite_start]Requirement 6: Verify the fail-fast strategy rejects negative amounts[cite: 39].
     */
    public function test_6_validation_rejects_negative_amounts()
    {
        // Arrange
        $invalidPayload = $this->basePayload;
        $invalidPayload['events'][0]['amount'] = -10.50;

        // Act
        $response = $this->postJson('/api/transfers', $invalidPayload);
        
        // Assert: 422 Unprocessable Entity, error on specific field, and zero database insertions
        $response->assertStatus(422)->assertJsonValidationErrors(['events.0.amount']);
        $this->assertDatabaseCount('transfer_events', 0);
    }

    /**
     * [cite_start]Requirement 7: Verify validation rejects payloads missing required fields[cite: 38].
     */
    public function test_7_validation_fails_on_missing_required_fields()
    {
        // Arrange: Missing 'event_id'
        $invalidPayload = ['events' => [['station_id' => 'S1', 'amount' => 100, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z']]]; 
        
        // Act & Assert
        $this->postJson('/api/transfers', $invalidPayload)
             ->assertStatus(422)
             ->assertJsonValidationErrors(['events.0.event_id']);
    }

    /**
     * [cite_start]Requirement 8: Verify dates are strictly validated against ISO8601 formatting[cite: 40].
     */
    public function test_8_validation_fails_on_invalid_date_format()
    {
        // Arrange: Missing the 'Z' and 'T' indicators required by ISO8601
        $invalidPayload = $this->basePayload;
        $invalidPayload['events'][0]['created_at'] = '2026-02-19 10:00:00'; 

        // Act & Assert
        $this->postJson('/api/transfers', $invalidPayload)
             ->assertStatus(422)
             ->assertJsonValidationErrors(['events.0.created_at']);
    }

    /**
     * Requirement 9: Verify the endpoint handles an empty events array gracefully.
     */
    public function test_9_validation_fails_on_empty_events_array()
    {
        $this->postJson('/api/transfers', ['events' => []])->assertStatus(422);
    }

    /**
     * Requirement 10: Verify the endpoint prevents structural payload errors.
     */
    public function test_10_validation_fails_if_payload_is_not_an_array()
    {
        $this->postJson('/api/transfers', ['events' => 'just a string'])->assertStatus(422);
    }

    // =========================================================================
    // SECTION 3: BUSINESS LOGIC & EDGE CASES (11-15)
    // =========================================================================

    /**
     * [cite_start]Edge Case 11: Verify unknown statuses are ingested but excluded from totals[cite: 41].
     */
    public function test_11_unknown_statuses_are_stored_but_do_not_affect_approved_totals()
    {
        // Arrange: Insert one approved and one unknown status
        $this->postJson('/api/transfers', [
            'events' => [
                ['event_id' => 'e1', 'station_id' => 'S1', 'amount' => 100, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z'],
                ['event_id' => 'e2', 'station_id' => 'S1', 'amount' => 500, 'status' => 'pending_review', 'created_at' => '2026-02-19T10:01:00Z'], 
            ]
        ]);

        // Act & Assert: Events count is 2, but total amount only calculates the 'approved' 100.
        $this->getJson('/api/stations/S1/summary')
             ->assertJson(['total_approved_amount' => 100, 'events_count' => 2]); 
    }

    /**
     * Edge Case 12: Verify valid payloads with a 0 amount are accepted natively.
     */
    public function test_12_zero_amount_is_accepted_and_processed()
    {
        $this->postJson('/api/transfers', [
            'events' => [['event_id' => 'e1', 'station_id' => 'S1', 'amount' => 0, 'status' => 'approved', 'created_at' => '2026-02-19T10:00:00Z']]
        ])->assertStatus(200);

        $this->assertDatabaseHas('transfer_events', ['event_id' => 'e1', 'amount' => 0]);
    }

    /**
     * Edge Case 13: Verify querying a non-existent station does not throw a 500 error.
     */
    public function test_13_summary_endpoint_returns_zeros_for_unknown_station()
    {
        $this->getJson('/api/stations/UNKNOWN_STATION/summary')
             ->assertStatus(200)
             ->assertJson(['station_id' => 'UNKNOWN_STATION', 'total_approved_amount' => 0, 'events_count' => 0]);
    }

    /**
     * Custom Logic 14: Verify identical event_ids with differing amounts update the record.
     */
    public function test_14_existing_event_with_changed_amount_overwrites_and_updates_summary()
    {
        // Arrange: Initial Insert
        $this->postJson('/api/transfers', $this->basePayload);
        
        // Act: Send same event_id but DIFFERENT amount to simulate an overwrite/update
        $updatePayload = $this->basePayload;
        $updatePayload['events'][0]['amount'] = 500; 
        $response = $this->postJson('/api/transfers', $updatePayload);
        
        // Assert: Counts it as 1 inserted (updated) and 1 duplicate (untouched second record)
        $response->assertJson(['inserted' => 1, 'duplicates' => 1]);

        // Assert: The summary amount reflects the newly updated 500 instead of 100.50
        $this->getJson('/api/stations/S1/summary')
             ->assertJson(['total_approved_amount' => 500, 'events_count' => 2]);
    }

    /**
     * Custom Logic 15: Verify identical event_ids with differing statuses update the record.
     */
    public function test_15_existing_event_with_changed_status_overwrites_and_updates_summary()
    {
        // Arrange: Initial Insert (100.50 is 'approved')
        $this->postJson('/api/transfers', $this->basePayload);
        
        // Act: Send same event_id but change status to 'declined'
        $updatePayload = $this->basePayload;
        $updatePayload['events'][0]['status'] = 'declined'; 
        $this->postJson('/api/transfers', $updatePayload);

        // Assert: Summary drops to 0 because the approved event was overwritten to declined
        $this->getJson('/api/stations/S1/summary')
             ->assertJson(['total_approved_amount' => 0, 'events_count' => 2]);
    }
}