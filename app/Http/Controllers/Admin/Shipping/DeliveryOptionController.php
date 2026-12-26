<?php

namespace App\Http\Controllers\Admin\Shipping;

use App\Http\Controllers\BaseController;
use App\Models\DeliveryOption;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DeliveryOptionController extends BaseController
{
    private const INDEX_ROUTE = 'admin.settings.business-settings.shipping-method.index';

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'do_name'             => 'required|string|max:100',
            'do_description'      => 'nullable|string|max:255',
            'do_cost'             => 'required|numeric|min:0',
            'do_processing_hours' => 'required|integer|min:0|max:720',
            'do_duration_days'    => 'required|integer|min:0|max:30',
            'do_cutoff_time'      => 'required|date_format:H:i',
            'do_sort_order'       => 'nullable|integer|min:0',
        ]);

        DeliveryOption::create([
            'name'             => $request->do_name,
            'description'      => $request->do_description,
            'cost'             => currencyConverter($request->do_cost),
            'processing_hours' => $request->do_processing_hours,
            'duration_days'    => $request->do_duration_days,
            'cutoff_time'      => $request->do_cutoff_time . ':00',
            'status'           => true,
            'sort_order'       => $request->do_sort_order ?? 0,
        ]);

        ToastMagic::success(translate('Delivery option added successfully'));

        return redirect()->route(self::INDEX_ROUTE);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'do_name'             => 'required|string|max:100',
            'do_description'      => 'nullable|string|max:255',
            'do_cost'             => 'required|numeric|min:0',
            'do_processing_hours' => 'required|integer|min:0|max:720',
            'do_duration_days'    => 'required|integer|min:0|max:30',
            'do_cutoff_time'      => 'required|date_format:H:i',
            'do_sort_order'       => 'nullable|integer|min:0',
        ]);

        $option = DeliveryOption::findOrFail($id);

        $option->update([
            'name'             => $request->do_name,
            'description'      => $request->do_description,
            'cost'             => currencyConverter($request->do_cost),
            'processing_hours' => $request->do_processing_hours,
            'duration_days'    => $request->do_duration_days,
            'cutoff_time'      => $request->do_cutoff_time . ':00',
            'sort_order'       => $request->do_sort_order ?? $option->sort_order,
        ]);

        ToastMagic::success(translate('Delivery option updated successfully'));

        return redirect()->route(self::INDEX_ROUTE);
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $option = DeliveryOption::findOrFail($request->id);
        $option->update(['status' => (bool) $request->status]);

        return response()->json([
            'success' => 1,
            'message' => translate('Status updated successfully'),
        ]);
    }

    public function delete(Request $request): RedirectResponse
    {
        DeliveryOption::findOrFail($request->id)->delete();

        ToastMagic::success(translate('Delivery option deleted successfully'));

        return back();
    }
}
