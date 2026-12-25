<?php

namespace App\Traits;

use App\Mail\SendMail;
use App\Models\EmailTemplate;
use App\Models\SocialMedia;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Services\New\EmailTemplateService;
use App\Services\New\VendorService;
use Illuminate\Support\Facades\Mail;

trait EmailTemplateTrait
{
    use FileManagerTrait;

    private const MAIL_RECIPIENT_CUSTOMER = 'customer';

    private const MAIL_RECIPIENT_VENDOR = 'vendor';

    private const MAIL_RECIPIENT_DELIVERY_MAN = 'delivery-man';

    private const MAIL_RECIPIENT_ADMIN = 'admin';

    protected function textVariableFormat(
        $value, $userName = null, $adminName = null, $vendorName = null, $shopName = null, $shopId = null,
        $deliveryManName = null, $orderId = null, $emailId = null, bool $escapeValues = true)
    {
        $data = $value;
        if ($data) {
            $text = fn ($replacement) => $escapeValues ? e($replacement) : $replacement;
            $data = $userName ? str_replace('{userName}', $text($userName), $data) : $data;
            $data = $vendorName ? str_replace('{vendorName}', $text($vendorName), $data) : $data;
            $data = $adminName ? str_replace('{adminName}', $text($adminName), $data) : $data;
            $data = $shopName ? str_replace('{shopName}', $text($shopName), $data) : $data;
            $data = $shopName ? str_replace('{shopId}', $text($shopId), $data) : $data;
            $data = $deliveryManName ? str_replace('{deliveryManName}', $text($deliveryManName), $data) : $data;
            $data = $orderId ? str_replace('{orderId}', $text($orderId), $data) : $data;
            $data = $emailId ? str_replace('{emailId}', $text($emailId), $data) : $data;
        }

        return $data;
    }

    protected function sendingMailOrFail($sendMailTo, $userType, $templateName, $data = null, ?string $language = null): void
    {
        if (! app(BusinessSettingService::class)->isMailActive()) {
            $this->removeMailAttachment(data: $data);

            return;
        }

        useContentLanguage($language, function () use ($sendMailTo, $userType, $templateName, $data): void {
            $mail = $this->buildTemplateMail(userType: $userType, templateName: $templateName, data: $data);

            if ($mail !== null) {
                Mail::to($sendMailTo)->send($mail);
            }
        });

        $this->removeMailAttachment(data: $data);
    }

    protected function removeMailAttachment(?array $data): void
    {
        if (isset($data['attachmentPath']) && is_file($data['attachmentPath'])) {
            unlink($data['attachmentPath']);
        }
    }

    protected function findMailRecipientLanguage(?string $userType, ?string $email): ?string
    {
        return match ($userType) {
            self::MAIL_RECIPIENT_CUSTOMER => app(CustomerService::class)->findAppLanguageByEmail(email: $email),
            self::MAIL_RECIPIENT_VENDOR => app(VendorService::class)->findAppLanguageByEmail(email: $email),
            self::MAIL_RECIPIENT_DELIVERY_MAN => app(DeliveryManService::class)->findAppLanguageByEmail(email: $email),
            self::MAIL_RECIPIENT_ADMIN => getSystemDefaultLanguage(),
            default => null,
        };
    }

    private function buildTemplateMail($userType, $templateName, $data): ?SendMail
    {
        $template = EmailTemplate::with('translationCurrentLanguage')->where(['user_type' => $userType, 'template_name' => $templateName])->first();
        if (! $template || $template['status'] != 1) {
            return null;
        }

        foreach ($template->translationCurrentLanguage ?? [] as $translate) {
            $template['title'] = $translate->key == 'title' ? $translate->value : $template['title'];
            $template['body'] = $translate->key == 'body' ? $translate->value : $template['body'];
            $template['footer_text'] = $translate->key == 'footer_text' ? $translate->value : $template['footer_text'];
            $template['copyright_text'] = $translate->key == 'copyright_text' ? $translate->value : $template['copyright_text'];
            $template['button_name'] = $translate->key == 'button_name' ? $translate->value : $template['button_name'];
        }
        $socialMedia = SocialMedia::where(['status' => 1])->get();
        $template['body'] = $this->textVariableFormat(
            value: $template['body'],
            userName: $data['userName'] ?? null,
            adminName: $data['adminName'] ?? null,
            vendorName: $data['vendorName'] ?? null,
            shopName: $data['shopName'] ?? null,
            shopId: $data['shopId'] ?? null,
            deliveryManName: $data['deliveryManName'] ?? null,
            orderId: $data['orderId'] ?? null,
            emailId: $data['emailId'] ?? null
        );
        $template['title'] = $this->textVariableFormat(
            value: $template['title'],
            userName: $data['userName'] ?? null,
            adminName: $data['adminName'] ?? null,
            vendorName: $data['vendorName'] ?? null,
            shopName: $data['shopName'] ?? null,
            deliveryManName: $data['deliveryManName'] ?? null,
            orderId: $data['orderId'] ?? null,
            escapeValues: false
        );
        $data['send-mail'] = true;

        return new SendMail($data, $template, $socialMedia);
    }

    public function getEmailTemplateDataForUpdate($userType): void
    {
        $emailTemplates = EmailTemplate::where(['user_type' => $userType])->get();
        $emailTemplateService = app(EmailTemplateService::class);
        $emailTemplateArray = $emailTemplateService->getTemplateNames(userType: $userType);
        foreach ($emailTemplateArray as $value) {
            $checkKey = $emailTemplates->where('template_name', $value)->first();
            if ($checkKey === null) {
                EmailTemplate::create($emailTemplateService->getDefaultAttributes(userType: $userType, templateName: $value));
            }
        }
        foreach ($emailTemplates as $value) {
            if (! in_array($value['template_name'], $emailTemplateArray)) {
                EmailTemplate::find($value['id'])->delete();
            }
        }
    }
}
