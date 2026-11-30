<?php

namespace App\Http\Resources\Account;

use App\Models\SowingMethod;
use App\Models\SowingMethodImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * One method in the farmer's Sowing / Planting Method picker, in the request locale. `other_title`
 * is the title in the other language. `$unavailable` is why the farmer cannot choose it
 * (`not_for_crop` or `no_longer_available`), or null when they can.
 */
class SowingMethodOptionResource extends JsonResource
{
    public function __construct(SowingMethod $method, private ?string $unavailable = null)
    {
        parent::__construct($method);
    }

    public function toArray(Request $request): array
    {
        /** @var SowingMethod $method */
        $method = $this->resource;
        $translation = $method->translation();
        $otherLocale = collect(array_keys(config('languages.supported')))->first(fn (string $locale): bool => $locale !== app()->getLocale());
        $otherTitle = $method->translations->firstWhere('locale', $otherLocale)?->title;
        $disk = Storage::disk(config('filesystems.sowing_method_images_disk'));
        $images = $method->images->map(fn (SowingMethodImage $image): string => $disk->url($image->image))->all();

        return [
            'code' => $method->code,
            'title' => $translation?->title,
            'other_title' => $otherTitle !== $translation?->title ? $otherTitle : null,
            'short_description' => $translation?->short_description,
            'image_url' => $images[0] ?? null,
            'available' => $this->unavailable === null,
            'unavailable_label' => $this->unavailable === null ? null : __("crop_timeline.sowing_method.{$this->unavailable}"),
            'details' => [
                'description' => $translation?->description,
                'advantages' => $translation?->advantages,
                'disadvantages' => $translation?->disadvantages,
                'suitable_conditions' => $translation?->suitable_conditions,
                'resource_requirements' => $translation?->resource_requirements,
                'economic_considerations' => $translation?->economic_considerations,
                'important_considerations' => $translation?->important_considerations,
                'images' => $images,
            ],
        ];
    }
}
