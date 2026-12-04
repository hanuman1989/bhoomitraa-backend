<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FarmerSoilAssessmentResult extends Model
{
    use HasFactory;

    protected $fillable = ['assessment_type', 'soil_assessment_type_id', 'other_type'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farmer_soil_assessment_id' => 'integer', 'soil_assessment_type_id' => 'integer'];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(FarmerSoilAssessment::class, 'farmer_soil_assessment_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(SoilAssessmentType::class, 'soil_assessment_type_id');
    }
}
