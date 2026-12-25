<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Contest;
use App\Models\Diary;
use App\Rules\Locator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DiaryApiController extends Controller
{
    public function options()
    {
        return response()->json([
            'contests' => Contest::submissionActiveOrdered()->pluck('name'),
            'categories' => Category::allOrdered()->pluck('name'),
        ]);
    }

    public function store(Request $request)
    {
        if (! $request->isJson()) {
            return response()->json(['message' => 'Použijte application/json.'], 415);
        }
        if (! json_validate($request->getContent())) {
            return response()->json(['message' => 'Neplatný JSON.'], 400);
        }

        $contests = Contest::submissionActiveOrdered();
        $categories = Category::allOrdered();
        $validator = Validator::make($request->json()->all(), [
            'contest' => ['bail', 'required', 'string', Rule::in($contests->pluck('name'))],
            'category' => ['bail', 'required', 'string', Rule::in($categories->pluck('name'))],
            'callSign' => 'required|string|max:255',
            'qthName' => 'required|string|max:255',
            'qthLocator' => ['bail', 'required', 'string', 'size:6', new Locator],
            'qsoCount' => 'required|integer:strict|min:1|max:2147483647',
            'email' => 'required|string|max:255|email',
            'diaryUrl' => 'nullable|string|max:255|url:http,https',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        try {
            $diary = Diary::submit($data, $contests->firstWhere('name', $data['contest'])->id,
                $categories->firstWhere('name', $data['category'])->id);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['message' => 'Deník s tímto odkazem již existuje.'], 409);
        }

        return response()->json(['id' => $diary->id], 201);
    }
}
