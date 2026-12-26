<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Printing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Printing\StorePrinterRequest;
use App\Http\Requests\Printing\UpdatePrinterRequest;
use App\Http\Resources\OutletPrinterResource;
use App\Http\Resources\PrintJobResource;
use App\Models\OutletPrinter;
use App\Services\Printing\PrintJobService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrinterController extends Controller
{
    public function __construct(
        private readonly PrintJobService $printing,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OutletPrinter::class);

        $printers = $this->printing->printersForOutlet($this->outletContext->id(), true);

        return response()->json([
            'data' => OutletPrinterResource::collection($printers)->resolve($request),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $printer = $this->findPrinter($id);
        $this->authorize('view', $printer);

        return response()->json([
            'data' => new OutletPrinterResource($printer),
        ]);
    }

    public function store(StorePrinterRequest $request): JsonResponse
    {
        $this->authorize('create', OutletPrinter::class);

        $printer = $this->printing->createPrinter(
            $this->outletContext->id(),
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Printer created.',
            'data' => new OutletPrinterResource($printer),
        ], 201);
    }

    public function update(UpdatePrinterRequest $request, int $id): JsonResponse
    {
        $printer = $this->findPrinter($id);
        $this->authorize('update', $printer);

        $updated = $this->printing->updatePrinter($printer, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Printer updated.',
            'data' => new OutletPrinterResource($updated),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $printer = $this->findPrinter($id);
        $this->authorize('delete', $printer);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $this->printing->deletePrinter($printer, (int) $data['expected_version']);

        return response()->json([
            'message' => 'Printer deleted.',
        ]);
    }

    public function testPrint(Request $request, int $id): JsonResponse
    {
        $printer = $this->findPrinter($id);
        $this->authorize('testPrint', $printer);

        $job = $this->printing->testPrint($printer, $request->user());

        return response()->json([
            'message' => 'Test print job created.',
            'data' => new PrintJobResource($job->load('printer')),
        ], 201);
    }

    private function findPrinter(int $id): OutletPrinter
    {
        return OutletPrinter::query()
            ->where('outlet_id', $this->outletContext->id())
            ->findOrFail($id);
    }
}
