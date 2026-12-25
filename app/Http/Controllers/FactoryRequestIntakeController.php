<?php

namespace App\Http\Controllers;

use App\Intake\ConflictingSubmissionException;
use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use App\Intake\RequestIntake;
use App\Models\FactoryRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP intake entry point.
 *
 * Acknowledges durable intake only — no interpretation, no AI call, no
 * execution happens on this request.
 */
class FactoryRequestIntakeController extends Controller
{
    public function store(Request $request, RequestIntake $intake): JsonResponse
    {
        try {
            $payload = IntakePayload::fromArray($request->json()->all());
        } catch (MalformedEnvelopeException $exception) {
            return response()->json([
                'message' => 'The intake envelope is malformed.',
                'errors' => $exception->errors,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $intake->record($payload);
        } catch (ConflictingSubmissionException $exception) {
            return response()->json([
                'message' => 'This external submission ID was already recorded with different content.',
                'factory_request' => $this->represent($exception->existing),
            ], Response::HTTP_CONFLICT);
        }

        return response()->json(
            $this->represent($result->request),
            $result->created ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    private function represent(FactoryRequest $request): array
    {
        return [
            'id' => $request->id,
            'external_id' => $request->external_id,
            'status' => $request->status->value,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }
}
