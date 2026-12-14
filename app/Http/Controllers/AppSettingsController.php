<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AppSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('admin/EmailSettings', [
            'settings' => AppSetting::current()->only([
                'require_student_email_verification',
                'require_password_change_code',
            ]),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'require_student_email_verification' => ['required', 'boolean'],
            'require_password_change_code' => ['required', 'boolean'],
        ]);

        AppSetting::current()->fill($validated)->save();

        return response()->json([
            'success' => true,
            'message' => __('Email settings saved.'),
            'data' => $validated,
        ]);
    }
}
