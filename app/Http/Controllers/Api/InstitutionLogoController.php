<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Institution\StoreInstitutionLogoRequest;
use App\Http\Resources\InstitutionSettingResource;
use App\Models\InstitutionSetting;
use App\Services\Institution\InstitutionLogoService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

final class InstitutionLogoController
{
    public function show(Request $request): Response
    {
        $setting = InstitutionSetting::findOrFail(InstitutionSetting::SINGLETON_ID);
        abort_unless($setting->logo_path, 404);
        abort_if($request->has('v') && $request->query('v') !== $setting->logoVersion(), 409, 'La insignia cambió.');
        $bytes = Storage::disk('local')->get($setting->logo_path);
        abort_unless($bytes, 404);

        return response($bytes, 200, [
            'Content-Type' => str_ends_with($setting->logo_path, '.png') ? 'image/png' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(StoreInstitutionLogoRequest $request, InstitutionLogoService $logos): InstitutionSettingResource
    {
        return new InstitutionSettingResource($logos->change($request->file('logo')));
    }

    public function destroy(InstitutionLogoService $logos): InstitutionSettingResource
    {
        return new InstitutionSettingResource($logos->change(null));
    }
}
