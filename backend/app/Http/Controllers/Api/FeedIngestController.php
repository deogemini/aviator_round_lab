<?php

namespace App\Http\Controllers\Api;

use App\Enums\DataSource;
use App\Feeds\FeedIngestor;
use App\Feeds\NormalizedFeedEvent;
use App\Feeds\PlatformRegistry;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Signed push endpoint for operators that deliver a shared feed in the documented Lab event format.
 * Header: X-Lab-Signature: sha256=<hex HMAC-SHA256 of the raw body using the platform ingest secret>.
 */
class FeedIngestController extends Controller
{
    public function store(Request $request, string $platform, PlatformRegistry $registry, FeedIngestor $ingestor): JsonResponse
    {
        $operator = $registry->operator($platform);

        if ($operator === null || ! $operator->isAvailable()) {
            return response()->json(['message' => 'Integration unavailable for this platform.'], 404);
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), (string) $operator->ingestSecret());

        if (! hash_equals($expected, (string) $request->header('X-Lab-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = $request->json()->all();
        $events = isset($payload['events']) && is_array($payload['events']) ? $payload['events'] : [$payload];
        $receivedAt = CarbonImmutable::now();
        $results = [];

        foreach ($events as $index => $data) {
            try {
                $event = NormalizedFeedEvent::fromPayload(is_array($data) ? $data : [], $platform, DataSource::Live, $receivedAt);
                $results[] = ['index' => $index] + $ingestor->ingest($event);
            } catch (InvalidArgumentException $exception) {
                $results[] = ['index' => $index, 'status' => 'rejected', 'reason' => $exception->getMessage()];
            }
        }

        return response()->json(['results' => $results], 202);
    }
}
