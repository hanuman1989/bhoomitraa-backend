<?php

namespace Database\Seeders;

use App\Models\Season;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SeasonSeeder extends Seeder
{
    public function run(): void
    {
        $seasons = [
            'kharif' => [
                'start_month' => 6,
                'end_month' => 10,
                'icon' => 'leaf',
                'translations' => [
                    'en' => [
                        'name' => 'Kharif',
                        'description' => 'The monsoon cropping season in India. Crops are generally sown around the onset of the monsoon and harvested towards the end of the rainy season. Major crops include maize, pearl millet, sorghum, rice, groundnut, green gram and black gram.',
                    ],
                    'hi' => [
                        'name' => 'खरीफ',
                        'description' => 'भारत में वर्षा ऋतु की फसल उगाने का मौसम। इस मौसम में फसलों की बुवाई सामान्यतः मानसून के आगमन के समय तथा कटाई वर्षा ऋतु के अंत में की जाती है। प्रमुख फसलों में मक्का, बाजरा, ज्वार, धान, मूंगफली, मूंग और उड़द शामिल हैं।',
                    ],
                ],
            ],
            'rabi' => [
                'start_month' => 10,
                'end_month' => 4,
                'icon' => 'sprout',
                'translations' => [
                    'en' => [
                        'name' => 'Rabi',
                        'description' => 'The winter cropping season in India. Crops are generally sown after the monsoon and harvested during spring or early summer. Major crops include wheat, mustard, barley, chickpea and peas.',
                    ],
                    'hi' => [
                        'name' => 'रबी',
                        'description' => 'भारत में शीतकालीन फसल उगाने का मौसम। इस मौसम में फसलों की बुवाई सामान्यतः मानसून के बाद तथा कटाई वसंत ऋतु या गर्मी के प्रारंभ में की जाती है। प्रमुख फसलों में गेहूँ, सरसों, जौ, चना और मटर शामिल हैं।',
                    ],
                ],
            ],
            'zaid' => [
                'start_month' => 3,
                'end_month' => 6,
                'icon' => 'sun',
                'translations' => [
                    'en' => [
                        'name' => 'Zaid',
                        'description' => 'The short summer cropping season between the Rabi and Kharif seasons. Crops are generally grown with irrigation during the warmer months. Major crops include watermelon, muskmelon, cucumber and summer green gram.',
                    ],
                    'hi' => [
                        'name' => 'जायद',
                        'description' => 'रबी और खरीफ के बीच गर्मी के मौसम में फसल उगाने की छोटी अवधि। इस मौसम में फसलों की खेती सामान्यतः सिंचाई की सहायता से की जाती है। प्रमुख फसलों में तरबूज, खरबूजा, खीरा और ग्रीष्मकालीन मूंग शामिल हैं।',
                    ],
                ],
            ],
        ];

        DB::transaction(function () use ($seasons): void {
            foreach ($seasons as $slug => $values) {
                $season = Season::query()->firstOrCreate(['slug' => $slug], [
                    'start_month' => $values['start_month'],
                    'end_month' => $values['end_month'],
                    'icon' => $values['icon'],
                ]);
                $season->start_month = $values['start_month'];
                $season->end_month = $values['end_month'];
                if (! in_array($season->icon, Season::ICONS, true)) {
                    $season->icon = $values['icon'];
                }
                $season->is_active = true;
                $season->save();

                foreach ($values['translations'] as $locale => $translation) {
                    $season->translations()->updateOrCreate(['locale' => $locale], $translation);
                }
            }
        }, attempts: 3);
    }
}
