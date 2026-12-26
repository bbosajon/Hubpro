<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryAreaController extends Controller
{
    public function index(Request $request)
    {
        return view('admin-views.delivery-areas', [
            'areas' => DB::table('delivery_areas')->orderBy('region')->orderBy('name')->get(),
            'edit' => DB::table('delivery_areas')->find($request->query('edit')),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $id = $request->input('id');
        $data = $request->validate([
            'region' => 'required|string|max:100',
            'name' => ['required', 'string', 'max:100', Rule::unique('delivery_areas')->where('region', $request->input('region'))->ignore($id)],
            'instant_fee' => 'nullable|integer|min:0|max:10000000',
            'pickup_fee' => 'nullable|integer|min:0|max:10000000',
            'door_fee' => 'nullable|integer|min:0|max:10000000',
            'pickup_days' => 'required|integer|min:0|max:60',
            'door_days' => 'required|integer|min:0|max:60',
            'pickup_station' => 'nullable|string|max:255',
        ]);
        $data['status'] = $request->boolean('status');
        $data['updated_at'] = now();

        $id
            ? DB::table('delivery_areas')->where('id', $id)->update($data)
            : DB::table('delivery_areas')->insert($data + ['created_at' => now()]);

        return redirect()->route('admin.delivery-areas.index')->with('delivery_message', 'Area saved');
    }

    public function delete(int $id): RedirectResponse
    {
        DB::table('delivery_areas')->where('id', $id)->delete();

        return redirect()->route('admin.delivery-areas.index')->with('delivery_message', 'Area deleted');
    }
}
