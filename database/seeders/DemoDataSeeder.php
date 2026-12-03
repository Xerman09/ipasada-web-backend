<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Models\SosIncident;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTransaction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;

/**
 * Local-only demo data so the portals have something to show.
 * Every demo login (portal, rider and passenger) shares DEMO_ACCOUNT_PASSWORD from .env.
 */
class DemoDataSeeder extends Seeder
{
    private const SRID = 4326;

    private int $phone = 9170000100;

    private string $password;

    public function run(): void
    {
        $this->password = Hash::make(env('DEMO_ACCOUNT_PASSWORD') ?: Str::random(32));
        if (! env('DEMO_ACCOUNT_PASSWORD')) {
            $this->command?->warn('DEMO_ACCOUNT_PASSWORD is not set; demo accounts get a random password.');
        }

        $todaA = Toda::where('code', 'SPL-POB-01')->firstOrFail();
        $terminalA = Terminal::where('toda_id', $todaA->id)->firstOrFail();

        // Portal accounts
        $todaA->president->update(['full_name' => 'Rogelio Manalastas', 'password' => $this->password]);
        User::updateOrCreate(['phone_number' => '+639000000002'], [
            'full_name' => 'Celeste Ilagan', 'email' => 'admin@itrike.local', 'password' => $this->password,
            'role' => UserRole::ADMIN, 'phone_verified_at' => now(),
        ]);

        [$todaB, $terminalB] = $this->secondToda();

        // TODA A drivers
        $approved = [];
        foreach ([
            ['Jun Dela Cruz', 'T-014', '214-KJM', 182.50], ['Romeo Bautista', 'T-027', '388-PLB', 96.00],
            ['Ariel Mendoza', 'T-031', '5512-AE', 240.25], ['Noel Villanueva', 'T-042', '617-RTD', -18.40],
            ['Ricardo Santos', 'T-055', '903-HNQ', 54.75], ['Efren Castillo', 'T-063', '1287-MB', 310.00],
        ] as [$name, $body, $plate, $balance]) {
            $approved[] = $this->driver($name, $todaA, 'APPROVED', $body, $plate, $balance);
        }

        // Queue at terminal A (one stale heartbeat, Noel locked so not queued).
        $queueOrder = [[$approved[0], 12], [$approved[2], 25], [$approved[4], 140], [$approved[5], 8]];
        foreach ($queueOrder as $i => [$driver, $secondsAgo]) {
            TerminalQueue::create([
                'terminal_id' => $terminalA->id, 'driver_id' => $driver->id, 'queue_position' => $i + 1,
                'status' => $i === 0 ? 'OFFERED' : 'WAITING', 'last_heartbeat_at' => now()->subSeconds($secondsAgo),
                'joined_at' => now()->subMinutes(40 - $i * 7),
            ]);
        }

        // Applicants
        $this->driver('Dante Ramos', $todaA, 'SUBMITTED', 'T-071', '442-VCX');
        $this->driver('Jomar Reyes', $todaA, 'SUBMITTED', 'T-078', '7731-JR');
        $endorsed = $this->driver('Leonardo Garcia', $todaA, 'ENDORSED_BY_TODA', 'T-084', '159-LGA');
        KycVerification::create(['user_id' => $endorsed->id, 'status' => 'VERIFIED', 'liveness_score' => 97.40, 'id_type' => 'LTO_LICENSE', 'id_number_hash' => hash('sha256', 'N0312345678')]);
        $this->driver('Christopher Aquino', $todaA, 'REJECTED', 'T-090', '268-CAQ');

        // TODA B drivers
        foreach ([['Ronnie Navarro', 'B-003', '334-RNV'], ['Marvin Tolentino', 'B-011', '851-MTL']] as $i => [$name, $body, $plate]) {
            $d = $this->driver($name, $todaB, 'APPROVED', $body, $plate, 120);
            TerminalQueue::create([
                'terminal_id' => $terminalB->id, 'driver_id' => $d->id, 'queue_position' => $i + 1, 'status' => 'WAITING',
                'last_heartbeat_at' => now()->subSeconds(20 + $i * 9), 'joined_at' => now()->subMinutes(15 - $i * 4),
            ]);
        }

        $this->tripsAndSos($todaA, $terminalA, $approved);

        // Phase 25: a town official who reads every TODA in the sample town.
        User::updateOrCreate(['phone_number' => '+639000000004'], [
            'full_name' => 'Engr. Ramon Villanueva', 'password' => $this->password, 'role' => UserRole::LGU,
            'lgu_municipality' => 'Sample Municipality', 'phone_verified_at' => now(),
        ]);
    }

    private function secondToda(): array
    {
        [$lat, $lng] = [14.0997, 121.3353];
        $d = 0.008;
        $president = User::updateOrCreate(['phone_number' => '+639000000003'], [
            'full_name' => 'Imelda Sarmiento', 'password' => $this->password, 'role' => UserRole::TODA_PRESIDENT, 'phone_verified_at' => now(),
        ]);
        $ring = [[$lat - $d, $lng - $d], [$lat - $d, $lng + $d], [$lat + $d, $lng + $d], [$lat + $d, $lng - $d], [$lat - $d, $lng - $d]];
        $toda = Toda::updateOrCreate(['code' => 'SPL-SNR-02'], [
            'name' => 'San Rafael Riverside TODA', 'lgu_municipality' => 'Sample Municipality', 'president_user_id' => $president->id,
            'boundary_polygon' => new Polygon([new LineString(array_map(fn ($p) => new Point($p[0], $p[1], self::SRID), $ring), self::SRID)], self::SRID),
        ]);
        $president->update(['toda_id' => $toda->id]);
        $terminal = Terminal::updateOrCreate(['toda_id' => $toda->id, 'name' => 'Riverside Chapel Terminal'], [
            'location' => new Point($lat, $lng, self::SRID), 'geofence_radius_meters' => 60, 'is_active' => true,
        ]);

        return [$toda, $terminal];
    }

    private function driver(string $name, Toda $toda, string $status, string $body, string $plate, ?float $balance = null): User
    {
        $user = User::create([
            'full_name' => $name, 'phone_number' => '+63'.$this->phone++, 'password' => $this->password,
            'role' => UserRole::DRIVER, 'phone_verified_at' => now(), 'device_fingerprint' => 'demo-'.Str::uuid(),
        ]);

        $profile = DriverProfile::create([
            'user_id' => $user->id, 'license_number' => 'N0'.random_int(1, 9).'-'.random_int(10, 99).'-'.random_int(100000, 999999),
            'license_expiration_date' => now()->addMonths(random_int(4, 30)), 'driver_code' => 'DRV-'.strtoupper(Str::random(6)),
            'verification_status' => $status, 'rating_avg' => random_int(430, 499) / 100, 'total_trips' => $status === 'APPROVED' ? random_int(40, 900) : 0,
        ]);
        $profile->forceFill(['updated_at' => now()->subHours(random_int(1, 60))])->saveQuietly();

        $endorsed = in_array($status, ['APPROVED', 'ENDORSED_BY_TODA'], true);
        DriverTodaMembership::create([
            'driver_id' => $user->id, 'toda_id' => $toda->id, 'body_number' => $body, 'is_active' => $endorsed,
            'endorsed_at' => $endorsed ? now()->subDays(random_int(2, 90)) : null,
            'approved_at' => $status === 'APPROVED' ? now()->subDays(1) : null,
        ]);

        Vehicle::create([
            'driver_id' => $user->id, 'plate_number' => $plate, 'mtop_number' => 'MTOP-'.random_int(2024, 2026).'-'.random_int(1000, 9999),
            'mtop_expiration_date' => now()->addMonths(random_int(3, 14)), 'make_model' => 'Honda TMX 155 sidecar',
            'chassis_number' => strtoupper(Str::random(12)), 'engine_number' => strtoupper(Str::random(10)),
        ]);

        foreach (['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR'] as $i => $type) {
            if ($status === 'SUBMITTED' && $i > 3) {
                continue; // one applicant document still missing
            }
            DriverDocument::create([
                'driver_id' => $user->id, 'document_type' => $type, 'file_path' => $this->samplePng($user->id, $type, $name),
                'expiration_date' => in_array($type, ['LTO_LICENSE', 'MTOP_FRANCHISE'], true) ? now()->addYear() : null,
                'is_verified' => $status === 'APPROVED',
            ]);
        }

        if ($balance !== null) {
            $wallet = DriverWallet::create(['driver_id' => $user->id, 'balance' => $balance, 'is_locked' => $balance < 0]);
            WalletTransaction::create(['wallet_id' => $wallet->id, 'amount' => max(50, $balance + 40), 'type' => 'TOP_UP', 'description' => 'TODA cash-in']);
            WalletTransaction::create(['wallet_id' => $wallet->id, 'amount' => -40, 'type' => 'COMMISSION_DEDUCTION', 'description' => '10% commission']);
        }

        return $user;
    }

    /** Writes a placeholder ID scan into the private vault (never public). */
    private function samplePng(string $driverId, string $type, string $name): string
    {
        $img = imagecreatetruecolor(640, 400);
        imagefill($img, 0, 0, imagecolorallocate($img, 248, 250, 252));
        imagefilledrectangle($img, 0, 0, 640, 64, imagecolorallocate($img, 15, 30, 54));
        $amber = imagecolorallocate($img, 245, 158, 11);
        $slate = imagecolorallocate($img, 30, 50, 80);
        imagestring($img, 5, 24, 24, 'iTrike sample document', $amber);
        imagestring($img, 5, 24, 120, str_replace('_', ' ', $type), $slate);
        imagestring($img, 4, 24, 160, $name, $slate);
        imagestring($img, 3, 24, 360, 'Demo data. Not a real government record.', $slate);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);

        $path = "drivers/{$driverId}/".Str::uuid().'.png';
        Storage::disk('private_vault')->put($path, $png);

        return $path;
    }

    private function tripsAndSos(Toda $toda, Terminal $terminal, array $drivers): void
    {
        $passengers = collect(['Maria Clarisse Ocampo', 'Liza Fernandez', 'Paolo Manalo'])->map(function ($name) {
            $u = User::create([
                'full_name' => $name, 'phone_number' => '+63'.$this->phone++, 'password' => $this->password,
                'role' => UserRole::PASSENGER, 'phone_verified_at' => now(), 'device_fingerprint' => 'demo-'.Str::uuid(),
            ]);
            PassengerProfile::create(['user_id' => $u->id]);

            return $u;
        });

        $origin = $terminal->location;
        $point = fn (float $dLat, float $dLng) => new Point($origin->latitude + $dLat, $origin->longitude + $dLng, self::SRID);

        // Completed trips today
        foreach ([[0.004, 0.003, 27.50, 0], [-0.002, 0.006, 32.00, 1], [0.006, -0.002, 30.25, 2], [0.001, -0.005, 25.00, 0], [-0.005, -0.001, 28.75, 1]] as $i => [$la, $ln, $fare, $p]) {
            $driver = $drivers[$i % count($drivers)];
            $trip = Trip::create([
                'toda_id' => $toda->id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->first()->id,
                'trip_type' => $i % 2 ? 'WERIDE' : 'IRIDE', 'status' => 'COMPLETED',
                'started_at' => now()->subMinutes(200 - $i * 30), 'completed_at' => now()->subMinutes(185 - $i * 30),
            ]);
            $this->booking($trip, $passengers[$p], $point(0, 0), $point($la, $ln), 'COMPLETED', $fare);
        }

        // Active trip with live breadcrumbs and an SOS
        $driver = $drivers[1];
        $trip = Trip::create([
            'toda_id' => $toda->id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->first()->id,
            'trip_type' => 'IRIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()->subMinutes(6),
        ]);
        $booking = $this->booking($trip, $passengers[0], $point(0, 0), $point(0.004, -0.006), 'BOARDED', 31.50,
            'Public Market Terminal', 'Sample Municipal Hall, Rizal Avenue');
        foreach ([0.001, 0.0025, 0.004] as $k => $step) {
            TripLocationTrack::create([
                'trip_id' => $trip->id, 'driver_id' => $driver->id, 'location' => $point($step, -$step * 1.5),
                'speed_kmh' => 18 + $k * 3, 'heading' => 32, 'recorded_at' => now()->subSeconds(90 - $k * 30),
            ]);
        }
        TerminalQueue::create([
            'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'queue_position' => 0, 'status' => 'ON_TRIP',
            'last_heartbeat_at' => now()->subSeconds(10), 'joined_at' => now()->subHour(),
        ]);

        SosIncident::create(['trip_id' => $trip->id, 'reported_by_user_id' => $passengers[0]->id, 'location' => $point(0.0025, -0.00375), 'status' => 'TRIGGERED']);
        SosIncident::create(['trip_id' => null, 'reported_by_user_id' => $drivers[3]->id, 'location' => $point(-0.003, 0.002), 'status' => 'RESOLVED', 'resolved_at' => now()->subHours(3)]);

        $this->command?->info('Demo shared trip link: '.route('track.show', $booking->share_token));
    }

    private function booking(Trip $trip, User $passenger, Point $pickup, Point $dropoff, string $status, float $fare, ?string $from = null, ?string $to = null): Booking
    {
        return Booking::create([
            'trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => $trip->trip_type,
            'pickup_location' => $pickup, 'dropoff_location' => $dropoff,
            'pickup_address' => $from ?? 'Public Market Terminal', 'dropoff_address' => $to,
            'origin_barangay' => 'Poblacion', 'origin_municipality' => 'Sample Municipality', 'origin_province' => 'Laguna',
            'pickup_distance_offset_meters' => random_int(3, 40), 'calculated_fare' => $fare,
            'boarding_pin' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
            'share_token' => Str::random(64), 'status' => $status,
        ]);
    }
}
