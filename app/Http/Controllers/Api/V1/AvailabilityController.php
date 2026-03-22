<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AvailabilityController extends Controller
{
    public function slots(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'date' => 'required|date|after_or_equal:today',
            'service_bay_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Mock response - replace with actual logic
        return response()->json([
            'date' => $request->date,
            'service_bay_id' => $request->service_bay_id,
            'slots' => [
                ['time' => '09:00', 'available' => true],
                ['time' => '10:00', 'available' => true],
                ['time' => '11:00', 'available' => false],
                ['time' => '14:00', 'available' => true],
                ['time' => '15:00', 'available' => true],
            ]
        ]);
    }

    public function technicians(Request $request)
    {
        // Mock response
        return response()->json([
            'technicians' => [
                ['id' => 1, 'name' => 'John Doe', 'specialization' => 'Engine'],
                ['id' => 2, 'name' => 'Jane Smith', 'specialization' => 'Electrical'],
            ]
        ]);
    }

    public function serviceBays(Request $request)
    {
        // Mock response
        return response()->json([
            'service_bays' => [
                ['id' => 1, 'name' => 'Bay 1', 'type' => 'General'],
                ['id' => 2, 'name' => 'Bay 2', 'type' => 'Diagnostic'],
            ]
        ]);
    }
}
