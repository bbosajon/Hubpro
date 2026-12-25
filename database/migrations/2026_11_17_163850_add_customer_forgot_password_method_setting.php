<?php

use App\Enums\EmailTemplateKey;
use App\Services\New\BusinessSettingService;
use App\Services\New\EmailTemplateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CUSTOMER_USER_TYPE = 'customer';

    public function up(): void
    {
        DB::table('business_settings')->insertOrIgnore([
            'type' => BusinessSettingService::CUSTOMER_FORGOT_PASSWORD_METHOD,
            'value' => BusinessSettingService::FORGOT_PASSWORD_METHOD_PHONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $emailTemplateService = app(EmailTemplateService::class);
        $templateKey = ['user_type' => self::CUSTOMER_USER_TYPE, 'template_name' => EmailTemplateKey::FORGET_PASSWORD];

        if ($emailTemplateService->findBy(params: $templateKey) === null) {
            $emailTemplateService->create(data: $emailTemplateService->getDefaultAttributes(
                userType: self::CUSTOMER_USER_TYPE,
                templateName: EmailTemplateKey::FORGET_PASSWORD,
            ));
        }
    }

    public function down(): void {}
};
