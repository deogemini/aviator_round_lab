<?php

namespace App\Http\Controllers\Api;

use App\Feeds\RoundHistoryImporter;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportRoundsRequest;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class ImportController extends Controller
{
    public function store(ImportRoundsRequest $request, RoundHistoryImporter $importer): JsonResponse
    {
        try {
            $result = $importer->import(
                $request->validated('label'),
                $request->validated('text'),
                $request->validated('order') === 'newest_first',
                (bool) $request->validated('continues_previous', false),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['text' => [$exception->getMessage()]]], 422);
        }

        return response()->json(['data' => $result + [
            'note' => 'Imported history has round order but no times: order-based experiments run; clock-minute, duration and 7x-timing experiments are not applicable.',
        ]], 201);
    }
}
