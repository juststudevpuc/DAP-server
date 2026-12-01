<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocRequirementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $search = is_string($search) ? trim($search) : '';

        $requirements = $request->user()
            ->docRequirements()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $pattern = "%{$search}%";
                    $query->where('company', 'like', $pattern)
                        ->orWhere('code', 'like', $pattern)
                        ->orWhere('request_name', 'like', $pattern);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json($requirements);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules(true));
        $requirement = $request->user()->docRequirements()->create($validated);

        return response()->json($requirement, 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($request->user()->docRequirements()->findOrFail($id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $requirement = $request->user()->docRequirements()->findOrFail($id);
        $requirement->update($request->validate($this->rules(false)));

        return response()->json($requirement->refresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->docRequirements()->findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'company' => [$required, 'string', 'max:255'],
            'business_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:255'],
            'package' => ['sometimes', 'nullable', 'string', 'max:255'],
            'request_name' => [$required, 'string', 'max:255'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'request_date' => ['sometimes', 'nullable', 'date'],
            'salesperson' => ['sometimes', 'nullable', 'string', 'max:255'],
            'usage' => ['sometimes', 'string', 'max:255'],
            'important' => ['sometimes', 'nullable', 'string', 'max:255'],
            'requirement_summary' => ['sometimes', 'nullable', 'string'],
            'impact_of_requirement' => ['sometimes', 'nullable', 'string'],
            'purpose' => ['sometimes', 'nullable', 'string'],
            'proposed_solution' => ['sometimes', 'nullable', 'string'],
            'prepared_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'prepared_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'confirmed_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'confirmed_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'checked_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'checked_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'approved_by_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'approved_by_date' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:draft,confirmed,approved'],
        ];
    }
}
