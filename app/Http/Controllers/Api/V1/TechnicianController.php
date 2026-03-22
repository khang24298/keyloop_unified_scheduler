<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Technician\StoreTechnicianRequest;
use App\Http\Resources\TechnicianResource;
use App\Services\Domain\Technician\TechnicianService;
use Illuminate\Http\JsonResponse;

class TechnicianController extends Controller
{
    public function __construct(private TechnicianService $service) {}

    public function store(StoreTechnicianRequest $request): JsonResponse
    {
        $technician = $this->service->register($request->validated());

        return (new TechnicianResource($technician))
            ->response()
            ->setStatusCode(201);
    }
}
