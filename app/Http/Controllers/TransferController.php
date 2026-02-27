<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTransferBatchRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

/**
 * Class TransferController
 *
 * Handles the ingestion and summarization of transfer events.
 * Designed to process bulk payloads efficiently with strict idempotency checks.
 */
class TransferController extends Controller
{
    /**
     * Process and store a batch of transfer events.
     *
     * This method handles payload deduplication, checks against existing
     * database records to prevent redundant writes, and performs a bulk upsert.
     *
     * @param StoreTransferBatchRequest $request
     * @return JsonResponse
     */
    public function store(StoreTransferBatchRequest $request): JsonResponse
    {
        $events = $request->validated('events');
        $totalRequested = count($events);

        Log::info("Transfer batch processing initiated", ['total_requested' => $totalRequested]);

        try {
            // 1. Deduplicate the incoming payload by event_id to handle intra-payload duplicates
            Log::info("Starting payload deduplication");
            $uniqueIncomingEvents = collect($events)->keyBy('event_id');
            $intraPayloadDuplicatesCount = $totalRequested - $uniqueIncomingEvents->count();

            Log::debug("Payload deduplication complete", [
                'unique_count' => $uniqueIncomingEvents->count(),
                'intra_payload_duplicates' => $intraPayloadDuplicatesCount
            ]);

            // 2. Fetch existing records from the database to ensure idempotency
            $eventIds = $uniqueIncomingEvents->keys()->toArray();
            Log::info("Fetching existing database records for comparison", ['event_ids_count' => count($eventIds)]);

            $existingRecords = DB::table('transfer_events')
                ->whereIn('event_id', $eventIds)
                ->get()
                ->keyBy('event_id');

            Log::debug("Database fetch complete", ['existing_records_found' => $existingRecords->count()]);

            $recordsToUpsert = [];
            $dbDuplicatesCount = 0;
            $insertedCount = 0;

            // 3. Compare incoming events against existing records to build the upsert payload
            Log::info("Starting comparison of incoming events against existing records");

            foreach ($uniqueIncomingEvents as $eventId => $event) {
                $incomingDate = date('Y-m-d H:i:s', strtotime($event['created_at']));
                $incomingAmount = (float) $event['amount'];

                // Check if the exact event already exists in the database
                if ($existingRecords->has($eventId)) {
                    $existing = $existingRecords->get($eventId);

                    $isIdentical = $existing->station_id === $event['station_id']
                        && (float) $existing->amount === $incomingAmount
                        && $existing->status === $event['status']
                        && $existing->event_created_at === $incomingDate;

                    if ($isIdentical) {
                        $dbDuplicatesCount++;
                        Log::debug("Identical database record skipped", ['event_id' => $eventId]);
                        continue;
                    }
                }

                // Prepare the record for insertion or updating
                $recordsToUpsert[] = [
                    'event_id' => $eventId,
                    'station_id' => $event['station_id'],
                    'amount' => $incomingAmount,
                    'status' => $event['status'],
                    'event_created_at' => $incomingDate,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $insertedCount++;
            }

            Log::info("Comparison complete", [
                'records_to_upsert' => count($recordsToUpsert),
                'db_duplicates_skipped' => $dbDuplicatesCount
            ]);

            // 4. Execute the bulk upsert for new or modified records
            if (!empty($recordsToUpsert)) {
                Log::info("Executing database bulk upsert");
                DB::table('transfer_events')->upsert(
                    $recordsToUpsert,
                    ['event_id'],
                    ['station_id', 'amount', 'status', 'event_created_at', 'updated_at']
                );
                Log::info("Bulk upsert executed successfully");
            } else {
                Log::info("No new records to upsert");
            }

            $totalDuplicates = $intraPayloadDuplicatesCount + $dbDuplicatesCount;

            Log::info("Transfer batch successfully completed", [
                'inserted_or_updated' => $insertedCount,
                'total_duplicates' => $totalDuplicates
            ]);

            return response()->json([
                'inserted' => $insertedCount,
                'duplicates' => $totalDuplicates
            ], 200);

        } catch (Exception $e) {
            // Log the exception with context for easier debugging
            Log::error("Failed to process transfer batch", [
                'error_message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);

            return response()->json([
                'error' => 'An error occurred while processing the transfer batch.'
            ], 500);
        }
    }

    /**
     * Retrieve a financial summary for a specific station.
     *
     * Aggregates the total number of events and the sum of approved amounts.
     *
     * @param string $stationId
     * @return JsonResponse
     */
    public function summary(string $stationId): JsonResponse
    {
        Log::info("Station summary request initiated", ['station_id' => $stationId]);

        try {
            Log::info("Executing aggregation query for station", ['station_id' => $stationId]);

            // Calculates totals: counts all events but only sums the amounts of 'approved' events
            $summary = DB::table('transfer_events')
                ->where('station_id', $stationId)
                ->selectRaw("
                        COUNT(id) as events_count,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'approved' THEN amount ELSE 0 END), 0) as total_approved_amount
                    ")
                ->first();

            Log::info("Station summary retrieved successfully", [
                'station_id' => $stationId,
                'events_count' => $summary->events_count,
                'total_approved_amount' => $summary->total_approved_amount
            ]);

            return response()->json([
                'station_id' => $stationId,
                'total_approved_amount' => (float) $summary->total_approved_amount,
                'events_count' => (int) $summary->events_count,
            ], 200);

        } catch (Exception $e) {
            Log::error("Failed to retrieve station summary", [
                'station_id' => $stationId,
                'error_message' => $e->getMessage()
            ]);

            return response()->json([
                'error' => 'An error occurred while retrieving the station summary.'
            ], 500);
        }
    }
}
