<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        $departments = Department::query()
            ->withCount('members')
            ->with('lead:id,name,email')
            ->orderBy('name')
            ->get()
            ->map(fn (Department $department) => $this->resource($department));

        return response()->json(['data' => $departments]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:255', 'unique:departments,code'],
            'lead_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $department = DB::transaction(function () use ($validator, $request): Department {
            $department = Department::create($validator->validated());
            AuditLogger::log(
                'department.created',
                $request,
                "Created department {$department->name}.",
                $department,
                ['name' => $department->name, 'code' => $department->code],
            );

            return $department;
        });

        return response()->json([
            'data' => $this->resource($department->load('lead:id,name,email')->loadCount('members')),
        ], 201);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:255', Rule::unique('departments', 'code')->ignore($department->id)],
            'lead_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        DB::transaction(function () use ($validator, $request, $department): void {
            $department->update($validator->validated());
            AuditLogger::log(
                'department.updated',
                $request,
                "Updated department {$department->name}.",
                $department,
                ['name' => $department->name, 'code' => $department->code],
            );
        });

        return response()->json([
            'data' => $this->resource($department->refresh()->load('lead:id,name,email')->loadCount('members')),
        ]);
    }

    public function destroy(Request $request, Department $department): JsonResponse
    {
        DB::transaction(function () use ($request, $department): void {
            AuditLogger::log(
                'department.deleted',
                $request,
                "Deleted department {$department->name}.",
                $department,
                ['name' => $department->name, 'code' => $department->code],
            );
            $department->delete();
        });

        return response()->json(['message' => 'Department deleted.']);
    }

    private function resource(Department $department): array
    {
        return [
            'id' => $department->id,
            'name' => $department->name,
            'code' => $department->code,
            'lead_id' => $department->lead_id,
            'lead' => $department->lead ? [
                'id' => $department->lead->id,
                'name' => $department->lead->name,
                'email' => $department->lead->email,
            ] : null,
            'members_count' => $department->members_count,
            'created_at' => $department->created_at?->utc()->toIso8601String(),
            'updated_at' => $department->updated_at?->utc()->toIso8601String(),
        ];
    }
}
