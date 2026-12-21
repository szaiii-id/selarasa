<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateModifierRulesRequest;
use App\Http\Resources\ModifierRulesResource;
use App\Services\ModifierOptionService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ModifierRuleController extends Controller
{
    public function __construct(
        private readonly ModifierOptionService $optionService
    ) {}

    public function index(int $option): JsonResponse
    {
        $model = $this->optionService->getRules($option);
        $this->authorize('viewRules', $model);

        return response()->json([
            'data' => new ModifierRulesResource($model),
        ], Response::HTTP_OK);
    }

    public function update(UpdateModifierRulesRequest $request, int $option): JsonResponse
    {
        $model = $this->optionService->get($option);
        $this->authorize('updateRules', $model);

        /** @var list<array<string, mixed>> $rules */
        $rules = $request->validated('rules');

        $updated = $this->optionService->replaceRules(
            $option,
            $rules,
            (int) $request->validated('expected_version'),
        );

        return response()->json([
            'message' => 'Modifier rules updated successfully.',
            'data' => new ModifierRulesResource($updated),
        ], Response::HTTP_OK);
    }
}
