<?php

namespace App\Http\Controllers;

use App\Http\Utilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DiaryKeyController extends Controller
{
    public function index()
    {
        return view('admin.diary-keys', [
            'title' => 'API klíče pro deníky',
            'keys' => DB::table('diary_api_keys')->latest('id')
                ->get(['id', 'name', 'created_at', 'last_used_at', 'revoked_at']),
        ]);
    }

    public function store(Request $request)
    {
        Utilities::validateCsrfToken();
        $validator = Validator::make($request->all(), ['name' => 'required|string|max:100']);
        if ($validator->fails()) {
            return redirect()->route('adminDiaryKeys')->with('errors', ['Zadejte název aplikace do 100 znaků.']);
        }

        $token = '4ro_'.bin2hex(random_bytes(32));
        $id = DB::table('diary_api_keys')->insertGetId([
            'name' => $validator->validated()['name'],
            'token_hash' => hash('sha256', $token),
            'created_at' => now(),
        ]);

        return response()->view('admin.diary-key-created', [
            'title' => 'Nový API klíč',
            'token' => $token,
            'id' => $id,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function revoke(int $id)
    {
        Utilities::validateCsrfToken();
        DB::table('diary_api_keys')->where('id', $id)->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        return redirect()->route('adminDiaryKeys')->with('successes', ['Klíč je neaktivní.']);
    }
}
