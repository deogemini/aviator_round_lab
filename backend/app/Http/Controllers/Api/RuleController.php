<?php

namespace App\Http\Controllers\Api;

use App\Forecasting\RuleRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRuleVersionRequest;
use App\Models\RuleVersion;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

class RuleController extends Controller
{
    public function index(RuleRegistry $registry): JsonResponse
    {
        $registry->ensureDefaults();
        $versions = RuleVersion::query()->orderBy('version')->get()->groupBy('rule_code');

        $rules = collect($registry->all())->map(function ($rule, $code) use ($versions) {
            $history = $versions->get($code, collect());
            $current = $history->last();

            return $current ? $rule->describe($current) + [
                'history' => $history->map(fn (RuleVersion $v) => [
                    'version' => $v->version,
                    'enabled' => $v->enabled,
                    'params' => $v->params,
                    'effective_from' => $v->effective_from->toIso8601ZuluString('millisecond'),
                    'effective_until' => $v->effective_until?->toIso8601ZuluString('millisecond'),
                    'notes' => $v->notes,
                ])->values(),
            ] : null;
        })->filter()->values();

        return response()->json(['data' => $rules]);
    }

    public function storeVersion(StoreRuleVersionRequest $request, string $code, RuleRegistry $registry): JsonResponse
    {
        abort_unless(isset($registry->all()[$code]), 404, 'Unknown rule.');

        try {
            $version = $registry->createVersion($code, $request->validated('params'), (bool) $request->validated('enabled'), $request->validated('notes'));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['params' => [$exception->getMessage()]]], 422);
        }

        return response()->json(['data' => $registry->get($code)->describe($version)], 201);
    }
}
