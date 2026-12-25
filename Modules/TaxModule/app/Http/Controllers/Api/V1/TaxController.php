<?php

namespace Modules\TaxModule\app\Http\Controllers\Api\V1;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Modules\TaxModule\app\Services\CalculateTaxService;
use Modules\TaxModule\app\Services\New\TaxService;

class TaxController extends Controller
{
    public function __construct(private readonly TaxService $taxService) {}

    public function getTaxVatList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'nullable|numeric',
            'offset' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $this->error_processor($validator)], 403);
        }

        $data = $this->taxService->getActiveRateList(
            dataLimit: min((int) ($request->limit ?? 50), BaseApiController::LIST_MAX_LIMIT),
            page: $request->offset ?? 1,
        );

        return response()->json($data->items(), 200);
    }

    public function getCalculateTax(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'totalProductAmount' => 'required|numeric',
            'productIds' => 'required',
            'categoryIds' => 'required',
            'quantity' => 'required',
            'additionalCharges' => 'nullable',
            'orderId' => 'nullable',
            'countryCode' => 'nullable',
            'taxPayer' => 'nullable',
            'addonIds' => 'nullable',
            'addonQuantity' => 'nullable',
            'addonCategoryIds' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $this->error_processor($validator)], 403);
        }

        $data = CalculateTaxService::getCalculatedTax(
            amount: $request->totalProductAmount,
            productIds: json_decode($request->productIds, true) ?? [],
            taxPayer: $request->taxPayer ?? 'vendor',
            storeData: false,
            additionalCharges: json_decode($request?->additionalCharges, true) ?? [],
            addonIds: json_decode($request->addonIds, true) ?? [],
            orderId: $request?->orderId,
            countryCode: $request?->countryCode
        );

        return response()->json($data);
    }

    private function error_processor($validator)
    {
        $err_keeper = [];
        foreach ($validator->errors()->getMessages() as $index => $error) {
            $err_keeper[] = ['code' => $index, 'message' => translate($error[0])];
        }

        return $err_keeper;
    }
}
