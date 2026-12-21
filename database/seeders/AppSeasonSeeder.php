<?php

namespace Database\Seeders;

use App\Models\AppSeason;
use Illuminate\Database\Seeder;

/** Phase 44: the starting seasons. Runs on every deploy; never overwrites what an admin changed. */
class AppSeasonSeeder extends Seeder
{
    public function run(): void
    {
        // code (also the look) => name, first day, last day, every year, greeting and message (English, Filipino)
        $seasons = [
            'NEW_YEAR' => ['New Year', '2026-12-27', '2027-01-05', true, 'Happy New Year!', 'Manigong Bagong Taon!', 'Ride safe, and keep clear of fireworks on the road.', 'Ingat sa biyahe, at umiwas sa paputok sa daan.'],
            'VALENTINES' => ['Valentine’s', '2027-02-10', '2027-02-15', true, 'Happy Valentine’s!', 'Maligayang Araw ng mga Puso!', 'Going to see someone special? Book your ride here.', 'May pupuntahan bang espesyal? Mag-book na rito.'],
            // Easter moves, so this one is set again each year.
            'HOLY_WEEK' => ['Holy Week', '2027-03-21', '2027-03-28', false, 'A quiet Holy Week to you', 'Mapayapang Semana Santa', 'Some roads close for processions. Please leave early.', 'May mga daang sarado para sa prusisyon. Umalis nang maaga.'],
            'SUMMER' => ['Summer', '2027-04-01', '2027-05-31', true, 'It’s summer!', 'Tag-init na!', 'Bring water, and wait for your ride in the shade.', 'Magdala ng tubig, at maghintay sa lilim.'],
            'INDEPENDENCE' => ['Independence Day', '2027-06-08', '2027-06-12', true, 'Happy Independence Day!', 'Maligayang Araw ng Kalayaan!', null, null],
            'RAINY' => ['Rainy season', '2027-06-01', '2027-10-31', true, 'It’s rainy season', 'Tag-ulan na', 'Bring an umbrella, and give your ride a few more minutes.', 'Magdala ng payong, at maglaan ng dagdag na oras.'],
            'UNDAS' => ['Undas', '2027-10-28', '2027-11-02', true, 'Remembering our loved ones', 'Ginugunita ang ating mga mahal sa buhay', 'Roads near cemeteries are busy. Please leave early.', 'Matrapik malapit sa sementeryo. Umalis nang maaga.'],
            'CHRISTMAS' => ['Christmas', '2026-11-15', '2026-12-26', true, 'Merry Christmas!', 'Maligayang Pasko!', 'Safe rides to Simbang Gabi and to family.', 'Ingat sa biyahe pa-Simbang Gabi at pauwi sa pamilya.'],
        ];
        foreach ($seasons as $code => [$name, $from, $to, $yearly, $en, $fil, $message, $messageFil]) {
            [, $banner, $text, $light, $dark] = AppSeason::LOOKS[$code];
            AppSeason::firstOrCreate(['code' => $code], [
                'name' => $name, 'look' => $code, 'starts_on' => $from, 'ends_on' => $to, 'repeats_yearly' => $yearly,
                'greeting' => $en, 'greeting_fil' => $fil, 'message' => $message, 'message_fil' => $messageFil,
                'banner_color' => $banner, 'text_color' => $text, 'accent_light' => $light, 'accent_dark' => $dark,
            ]);
        }
    }
}
