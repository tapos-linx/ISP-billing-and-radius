<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ImportSubscribersRequest;
use App\Jobs\ImportSubscriberJob;
use App\Models\ImportBatch;
use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Subscriber\ImportService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Phase 5: Bulk Subscriber Import/Export Controller
 *
 * Handles CSV/Excel bulk subscriber import with duplicate detection,
 * background processing, and progress tracking.
 */
class ImportController extends Controller
{
    protected ImportService $importService;

    protected ImportApplyRollbackService $applyRollbackService;

    public function __construct(
        ImportService $importService,
        ImportApplyRollbackService $applyRollbackService
    ) {
        $this->importService = $importService;
        $this->applyRollbackService = $applyRollbackService;
    }

    /**
     * Start a bulk subscriber import.
     */
    public function store(ImportSubscribersRequest $request): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'error' => 'Unauthenticated'], 401);
        }
        $tenantId = (int) $user->tenant_id;
        $migrationMode = (bool) $request->boolean('migration_mode', false);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        $path = $file->store('subscriber-imports', 'local');
        $fileName = $file->getClientOriginalName();

        $batch = $this->importService->createBatch([
            'file_name' => $fileName,
            'file_path' => $path,
            'total_rows' => 0, // will be updated after parsing
        ]);

        // Parse the uploaded CSV file into rows
        $rows = $this->parseCsvFile($file->getRealPath());

        $batch->update(['total_rows' => count($rows)]);

        // Dispatch background import job
        ImportSubscriberJob::dispatch(
            $batch->batch_id,
            $rows,
            $tenantId,
            $migrationMode
        );

        return response()->json([
            'success' => true,
            'data' => [
                'batch_id' => $batch->batch_id,
                'status' => 'pending',
                'total_rows' => count($rows),
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Get import batch status and progress.
     */
    public function show(string $batchId): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'error' => 'Unauthenticated'], 401);
        }
        $tenantId = (int) $user->tenant_id;

        $batch = ImportBatch::where('batch_id', $batchId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (! $batch) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Import batch not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'batch_id' => $batch->batch_id,
                'status' => $batch->status,
                'progress_percent' => $batch->progress_percent,
                'total_rows' => $batch->total_rows,
                'processed_rows' => $batch->processed_rows,
                'success_rows' => $batch->success_rows,
                'failed_rows' => $batch->failed_rows,
                'duplicate_rows' => $batch->duplicate_rows,
                'errors' => $batch->errors,
                'duplicate_preview' => $batch->duplicate_preview,
            ],
            'error' => null,
        ], 200);
    }

    /**
     * List import batches for the current tenant.
     */
    public function index(): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['success' => false, 'error' => 'Unauthenticated'], 401);
        }
        $tenantId = (int) $user->tenant_id;

        $perPage = min(max(request('per_page', 20), 1), 200);
        $batches = ImportBatch::where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $batches->items(),
            'meta' => [
                'page' => $batches->currentPage(),
                'per_page' => $batches->perPage(),
                'total' => $batches->total(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Create a validated/previewed import batch (password-redacted) ready for apply().
     */
    public function preview(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
        if ($tenantId === null) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Tenant context is required'], 403);
        }

        $validated = $request->validate([
            'file_name' => ['nullable', 'string', 'max:255'],
            'rows' => ['required', 'array', 'min:1', 'max:5000'],
            'rows.*.username' => ['nullable', 'string', 'max:64'],
            'rows.*.name' => ['nullable', 'string', 'max:64'],
            'rows.*.password' => ['nullable', 'string', 'max:128'],
            'rows.*.bandwidth_profile' => ['nullable', 'string', 'max:128'],
            'rows.*.rate_limit' => ['nullable', 'string', 'max:128'],
            'rows.*.profile' => ['nullable', 'string', 'max:128'],
            'rows.*.status' => ['nullable', 'string', 'max:32'],
            'rows.*.vlan_id' => ['nullable', 'integer', 'min:0', 'max:4095'],
            'rows.*.mac_address' => ['nullable', 'string', 'max:32'],
            'rows.*.phone_number' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $summary = $this->applyRollbackService->createPreviewBatch(
                tenantId: $tenantId,
                rows: $validated['rows'],
                fileName: isset($validated['file_name']) ? (string) $validated['file_name'] : 'mikrotik_preview.json',
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $summary, 'error' => null], 201);
    }

    /**
     * Atomically apply a previewed/validated import batch.
     */
    public function apply(Request $request, string $batchId): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
        if ($tenantId === null) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Tenant context is required'], 403);
        }

        try {
            $result = $this->applyRollbackService->apply($tenantId, $batchId);
        } catch (ModelNotFoundException) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Import batch not found'], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'error' => $e->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $result, 'error' => null], 200);
    }

    /**
     * Idempotently roll back an applied import batch.
     */
    public function rollback(Request $request, string $batchId): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
        if ($tenantId === null) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Tenant context is required'], 403);
        }

        $reason = $request->input('reason');
        $force = (bool) $request->boolean('force', false);

        try {
            $result = $this->applyRollbackService->rollback(
                $tenantId,
                $batchId,
                is_string($reason) ? $reason : null,
                $force
            );
        } catch (ModelNotFoundException) {
            return response()->json(['success' => false, 'data' => null, 'error' => 'Import batch not found'], 404);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'error' => $e->getMessage()], 409);
        }

        $httpStatus = ($result['status'] === 'conflict') ? 409 : 200;

        return response()->json(['success' => $result['status'] !== 'conflict', 'data' => $result, 'error' => $result['status'] === 'conflict' ? 'Rollback conflict detected' : null], $httpStatus);
    }

    private function resolveTenantId(): ?int
    {
        $ctxTenantId = app(TenantContext::class)->getTenantId();
        if ($ctxTenantId !== null && $ctxTenantId > 0) {
            return $ctxTenantId;
        }

        $user = Auth::user();
        if ($user !== null && (int) $user->tenant_id > 0) {
            return (int) $user->tenant_id;
        }

        return null;
    }

    /**
     * Parse a CSV file into an array of rows.
     */
    protected function parseCsvFile(string $path): array
    {
        $rows = [];
        $handle = fopen($path, 'r');

        if (! $handle) {
            return $rows;
        }

        $headers = fgetcsv($handle);

        if (! $headers) {
            fclose($handle);

            return $rows;
        }

        $headers = array_map(fn ($h) => trim((string) $h), $headers);

        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = array_combine($headers, array_map(fn ($v) => trim((string) $v), $row));
        }

        fclose($handle);

        return $rows;
    }
}
