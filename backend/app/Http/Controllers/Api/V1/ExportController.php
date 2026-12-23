<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ExportSubscribersRequest;
use App\Jobs\ExportSubscriberJob;
use App\Models\ExportBatch;
use App\Services\Subscriber\ExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 5: Bulk Subscriber Export Controller
 *
 * Handles CSV/Excel bulk subscriber export with filtering,
 * background processing, and download link generation.
 */
class ExportController extends Controller
{
    protected ExportService $exportService;

    public function __construct(ExportService $exportService)
    {
        $this->exportService = $exportService;
    }

    /**
     * Start a bulk subscriber export.
     */
    public function store(ExportSubscribersRequest $request): JsonResponse
    {
        $tenantId = (int) (Auth::user()->tenant_id ?? 0);
        $validated = $request->validated();

        $filters = $validated['filters'] ?? [];
        $format = $validated['format'] ?? 'csv';

        $batch = $this->exportService->createBatch($filters, $format);

        // Dispatch background export job
        ExportSubscriberJob::dispatch(
            $batch->batch_id,
            $filters,
            $tenantId,
            $format
        );

        return response()->json([
            'success' => true,
            'data' => [
                'batch_id' => $batch->batch_id,
                'status' => 'pending',
                'format' => $format,
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Get export batch status and progress.
     */
    public function show(string $batchId): JsonResponse
    {
        $tenantId = (int) (Auth::user()->tenant_id ?? 0);

        $batch = ExportBatch::where('batch_id', $batchId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (! $batch) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Export batch not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'batch_id' => $batch->batch_id,
                'format' => $batch->format,
                'status' => $batch->status,
                'progress_percent' => $batch->progress_percent,
                'total_rows' => $batch->total_rows,
                'processed_rows' => $batch->processed_rows,
                'file_size' => $batch->file_size,
                'file_size_human' => $batch->file_size_human,
                'download_url' => $batch->download_url,
                'filters' => $batch->filters,
                'errors' => $batch->errors,
                'started_at' => $batch->started_at?->toISOString(),
                'completed_at' => $batch->completed_at?->toISOString(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * List export batches for the current tenant.
     */
    public function index(): JsonResponse
    {
        $tenantId = (int) (Auth::user()->tenant_id ?? 0);

        $perPage = min(max(request('per_page', 20), 1), 200);
        $batches = ExportBatch::where('tenant_id', $tenantId)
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
     * Download export file.
     */
    public function download(string $batchId): Response
    {
        $tenantId = (int) (Auth::user()->tenant_id ?? 0);

        $batch = ExportBatch::where('batch_id', $batchId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (! $batch) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Export batch not found',
            ], 404);
        }

        if ($batch->status !== 'completed') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Export not completed yet',
            ], 400);
        }

        if (! $batch->file_path || ! Storage::disk('local')->exists($batch->file_path)) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Export file not found',
            ], 404);
        }

        $fileName = 'subscriber_export_'.$batch->batch_id.'.'.$batch->format;

        return response()->download(
            Storage::disk('local')->path($batch->file_path),
            $fileName
        );
    }

    /**
     * Get export statistics.
     */
    public function statistics(): JsonResponse
    {
        $tenantId = (int) (Auth::user()->tenant_id ?? 0);

        $stats = $this->exportService->getStatistics();

        // Filter by tenant
        $tenantStats = [
            'total' => ExportBatch::where('tenant_id', $tenantId)->count(),
            'pending' => ExportBatch::where('tenant_id', $tenantId)->where('status', 'pending')->count(),
            'processing' => ExportBatch::where('tenant_id', $tenantId)->where('status', 'processing')->count(),
            'completed' => ExportBatch::where('tenant_id', $tenantId)->where('status', 'completed')->count(),
            'failed' => ExportBatch::where('tenant_id', $tenantId)->where('status', 'failed')->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => array_merge($stats, $tenantStats),
            'error' => null,
        ], 200);
    }
}
