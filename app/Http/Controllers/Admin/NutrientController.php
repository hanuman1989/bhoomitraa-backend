<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FertilizerNutrient;
use Illuminate\Http\JsonResponse;

class NutrientController extends Controller
{
    public function options(): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => FertilizerNutrient::options(),
            'pagination' => null,
            'message' => __('fertilizers.nutrient_options_retrieved'),
        ]);
    }
}
