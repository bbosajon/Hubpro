<?php

namespace Modules\AI\app\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Modules\AI\app\Contracts\AuctionAIContract;
use Modules\AI\app\Http\Requests\GenerateProductTitleSuggestionRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\DescriptionAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\GeneralSetupAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\InfoAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\SeoSectionAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\ShippingPolicyAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\TitleAutoFillRequest;
use Modules\AI\app\Http\Requests\Shared\AuctionProduct\TitleFromImageRequest;
use Modules\AI\app\Services\New\AIContentGeneratorService;
use Modules\AI\app\Services\New\AISettingLogService;
use Modules\AI\app\Services\New\AISettingService;
use Modules\AI\app\Services\New\AuctionAIResponseParser;
use Modules\AI\app\Traits\ReportsGenerationFailure;
use Modules\AI\app\Utils\CurrentAuthUser;

class AuctionProductController extends Controller
{
    use ReportsGenerationFailure;

    private const SERVER_ERROR_STATUS = 500;

    private const MIN_HTTP_STATUS = 100;

    private const MAX_HTTP_STATUS = 599;

    private const DEMO_GENERATE_LIMIT = 10;

    public function __construct(
        private readonly AuctionAIContract $auctionAIService,
        private readonly AuctionAIResponseParser $auctionAIResponseParser,
        private readonly AIContentGeneratorService $aiContentGeneratorService,
        private readonly AISettingService $aiSettingService,
        private readonly AISettingLogService $aiSettingLogService,
    ) {}

    public function titleAutoFill(TitleAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseTitle(
            result: $this->auctionAIService->generateProductName(
                title: $request['name'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function descriptionAutoFill(DescriptionAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseDescription(
            result: $this->auctionAIService->generateProductDescription(
                title: $request['name'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function generalSetupAutoFill(GeneralSetupAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseGeneralSetup(
            result: $this->auctionAIService->generateGeneralSetup(
                title: $request['name'],
                description: $request['description'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function shippingPolicyAutoFill(ShippingPolicyAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseShippingPolicy(
            result: $this->auctionAIService->generateShippingPolicy(
                title: $request['name'],
                description: $request['description'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function auctionInfoAutoFill(InfoAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseAuctionInfo(
            result: $this->auctionAIService->generateAuctionInfo(
                title: $request['name'],
                description: $request['description'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function seoSectionAutoFill(SeoSectionAutoFillRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => $this->auctionAIResponseParser->parseSeo(
            result: $this->auctionAIService->generateSeoContent(
                title: $request['name'],
                description: $request['description'],
                langCode: $request['langCode'],
            ),
        ));
    }

    public function generateTitleFromImages(TitleFromImageRequest $request): JsonResponse
    {
        return $this->generatedResponse(function () use ($request): string {
            $imagePath = $this->aiContentGeneratorService->getAuctionImagePath(image: $request->file('image'));

            $result = $this->auctionAIService->generateProductNameFromImage(
                imageUrl: $imagePath['imageFullPath'],
                langCode: $request['langCode'],
            );

            $this->aiContentGeneratorService->deleteAiImage(imageName: $imagePath['imageName'], type: AIContentGeneratorService::TYPE_AUCTION);

            return $this->auctionAIResponseParser->parseTitle(result: $result);
        });
    }

    public function generateProductTitleSuggestion(GenerateProductTitleSuggestionRequest $request): JsonResponse
    {
        return $this->generatedResponse(fn () => json_decode($this->aiContentGeneratorService->generateContent(
            contentType: AIContentGeneratorService::CONTENT_PRODUCT_TITLE_SUGGESTION,
            context: $request['keywords'],
            langCode: $request['langCode'],
            description: $request['description'] ?? null,
        ), true));
    }

    private function generatedResponse(callable $generate): JsonResponse
    {
        try {
            return $this->successResponse(data: [
                'data' => $generate(),
                'remaining_count' => $this->remainingGenerateCount(),
            ]);
        } catch (Exception $exception) {
            return $this->errorResponse(
                message: $this->getPublicFailureMessage($exception),
                status: $this->responseStatus($exception),
            );
        }
    }

    private function responseStatus(Exception $exception): int
    {
        $code = (int) $exception->getCode();

        return $code >= self::MIN_HTTP_STATUS && $code <= self::MAX_HTTP_STATUS ? $code : self::SERVER_ERROR_STATUS;
    }

    private function remainingGenerateCount(): int
    {
        $actorId = CurrentAuthUser::isAdmin() ? null : CurrentAuthUser::id();
        $provider = $actorId ? $this->aiSettingService->findBy(params: []) : null;

        if ($provider === null) {
            return 0;
        }

        $generateLimit = $this->textGenerateLimit(provider: $provider);
        $log = $this->aiSettingLogService->findBy(params: ['seller_id' => $actorId]);

        if ($log === null) {
            return $generateLimit;
        }

        return $generateLimit > 0 && $log->total_generated_count < $generateLimit
            ? $generateLimit - $log->total_generated_count
            : 0;
    }

    private function textGenerateLimit(Model $provider): int
    {
        if (config('app.mode') === 'demo') {
            return self::DEMO_GENERATE_LIMIT;
        }

        return (int) (CurrentAuthUser::isCustomer()
            ? ($provider->customer_generate_limit ?? 0)
            : ($provider->generate_limit ?? 0));
    }
}
