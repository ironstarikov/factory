<?php

namespace App\Http\Controllers;

use App\Intake\ConflictingSubmissionException;
use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use App\Intake\RequestIntake;
use App\Intake\UnavailableRepositoryException;
use App\Models\FactoryRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP intake entry point.
 *
 * Acknowledges durable intake only — no interpretation, no AI call, no
 * execution happens on this request.
 *
 * Four outcomes, and each says exactly what happened: 201 for a newly admitted
 * request, 200 for a recognised repeat, 409 for a submission identity reused
 * with different content, and 422 both for an envelope that could not be
 * understood and for a repository target the Factory will not work on. The
 * last two are 422 together because both are the caller's own input being
 * refused before anything was recorded; the body distinguishes them.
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
        } catch (UnavailableRepositoryException $exception) {
            // Nothing was recorded and nothing was scheduled. The reason is a
            // stable identifier the caller can act on; the message names only
            // the repository ID the caller itself supplied, and discloses
            // nothing about credentials or the installation's configuration.
            return response()->json([
                'message' => 'The requested repository target is not available for new work.',
                'reason' => $exception->reason,
                'errors' => $exception->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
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

            // The persisted association and the effective reference, so a
            // caller that omitted `ref` learns which reference its request was
            // actually recorded against. Null only for a historical request
            // recorded before targeting became mandatory.
            'repository_id' => $request->repository_id,
            'target_ref' => $request->target_ref,

            'status' => $request->status->value,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }
}
