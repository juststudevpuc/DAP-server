<?php

namespace App\Http\Controllers;

use App\Exceptions\FlowchartGenerationException;
use App\Services\FlowchartGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FlowchartController extends Controller
{
    public function generate(Request $request, FlowchartGeneratorService $generator): JsonResponse
    {
        $input = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'purpose' => ['required', 'string'],
            'problems' => ['nullable', 'string'],
            'solutions' => ['nullable', 'string'],
            'platforms' => ['nullable', 'string'],
        ]);

        $apiKey = trim((string) $request->header('X-Gemini-Api-Key'));

        try {
            return response()->json($generator->generate($input, $apiKey !== '' ? $apiKey : null));
        } catch (FlowchartGenerationException $exception) {
            Log::error('Gemini flowchart generation failed.', [
                'status' => $exception->statusCode,
            ]);

            return response()->json(['message' => $exception->getMessage()], $exception->statusCode);
        }
    }
}
