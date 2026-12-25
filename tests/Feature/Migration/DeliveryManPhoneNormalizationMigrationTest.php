<?php

namespace Tests\Feature\Migration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class DeliveryManPhoneNormalizationMigrationTest extends TestCase
{
    use DatabaseTransactions;
    use RunsMigrationSteps;

    private const MIGRATION = 'database/migrations/2026_10_27_095000_upgrade_passport_and_harden_auth_tokens.php';

    public function test_legacy_phones_are_normalized_once_and_ambiguous_rows_are_logged_and_kept(): void
    {
        $prefixed = $this->insertDeliveryMan(phone: '+8801712345678', countryCode: '880', fullPhone: '+8801712345678');
        $formatted = $this->insertDeliveryMan(phone: '01712-345 678', countryCode: '+880', fullPhone: null);
        $withoutCode = $this->insertDeliveryMan(phone: '1712345679', countryCode: '', fullPhone: '1712345679');
        $mismatched = $this->insertDeliveryMan(phone: '+911712345678', countryCode: '880', fullPhone: '+911712345678');
        $prefixedWithoutCode = $this->insertDeliveryMan(phone: '+8801712345670', countryCode: null, fullPhone: null);

        Log::spy();
        $this->runMigration();

        $this->assertRow(id: $prefixed, phone: '1712345678', countryCode: '+880', fullPhone: '+8801712345678');
        $this->assertRow(id: $formatted, phone: '01712345678', countryCode: '+880', fullPhone: '+88001712345678');
        $this->assertRow(id: $withoutCode, phone: '1712345679', countryCode: null, fullPhone: '1712345679');
        $this->assertRow(id: $mismatched, phone: '+911712345678', countryCode: '880', fullPhone: '+911712345678');
        $this->assertRow(id: $prefixedWithoutCode, phone: '+8801712345670', countryCode: null, fullPhone: null);

        foreach ([$mismatched, $prefixedWithoutCode] as $ambiguousId) {
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['delivery_man_id'] ?? null) === $ambiguousId)->atLeast()->once();
        }

        $updatedAt = DB::table('delivery_men')->whereIn('id', [$prefixed, $formatted, $withoutCode])->pluck('updated_at', 'id')->all();
        $this->runMigration();

        $this->assertRow(id: $prefixed, phone: '1712345678', countryCode: '+880', fullPhone: '+8801712345678');
        $this->assertRow(id: $formatted, phone: '01712345678', countryCode: '+880', fullPhone: '+88001712345678');
        $this->assertSame($updatedAt, DB::table('delivery_men')->whereIn('id', [$prefixed, $formatted, $withoutCode])->pluck('updated_at', 'id')->all());
    }

    private function runMigration(): void
    {
        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'normalizeDeliveryManPhones');
    }

    private function assertRow(int $id, string $phone, ?string $countryCode, ?string $fullPhone): void
    {
        $row = DB::table('delivery_men')->where('id', $id)->first(['phone', 'country_code', 'full_phone']);

        $this->assertSame(['phone' => $phone, 'country_code' => $countryCode, 'full_phone' => $fullPhone], (array) $row, (string) $id);
    }

    private function insertDeliveryMan(string $phone, ?string $countryCode, ?string $fullPhone): int
    {
        return DB::table('delivery_men')->insertGetId([
            'seller_id' => 0,
            'f_name' => 'Legacy',
            'l_name' => 'Rider',
            'email' => 'legacy-rider-'.Str::lower(Str::random(10)).'@example.test',
            'country_code' => $countryCode,
            'phone' => $phone,
            'full_phone' => $fullPhone,
            'password' => 'x',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
    }
}
