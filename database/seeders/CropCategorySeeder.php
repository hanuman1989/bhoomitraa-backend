<?php

namespace Database\Seeders;

use App\Models\CropCategory;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CropCategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $path = database_path('data/crop-categories/Bhoomitraa_Crop_Categories.json');
        $categories = Validator::make(['categories' => File::json($path, JSON_THROW_ON_ERROR)], [
            'categories' => ['required', 'array', 'list'],
            'categories.*' => ['required', 'array:slug,is_active,translations'],
            'categories.*.slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'categories.*.is_active' => ['required', 'boolean'],
            'categories.*.translations' => ['bail', 'required', 'array', 'list', function (string $attribute, array $translations, Closure $fail): void {
                if (! in_array(config('languages.default'), array_column($translations, 'locale'), true)) {
                    $fail('Each crop category must include the default translation.');
                }
            }],
            'categories.*.translations.*' => ['required', 'array:locale,name,description'],
            'categories.*.translations.*.locale' => ['required', Rule::in(array_keys(config('languages.supported')))],
            'categories.*.translations.*.name' => ['required', 'string', 'max:255'],
            'categories.*.translations.*.description' => ['nullable', 'string', 'max:65535'],
        ])->validate()['categories'];

        DB::transaction(function () use ($categories): void {
            foreach ($categories as $record) {
                $category = CropCategory::query()->firstOrCreate(['slug' => $record['slug']]);
                if (! $category->wasRecentlyCreated) {
                    continue;
                }

                $category->translations()->createMany($record['translations']);
                $category->is_active = $record['is_active'];
                $category->save();
            }
        }, attempts: 3);
    }
}
