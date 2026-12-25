<?php

namespace App\Http\Controllers;

use App\Services\Automation\StandApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StandApiController
{
    public function __invoke(Request $request, StandApi $api): JsonResponse
    {
        $path = $request->route()->parameters();
        $action = $path['action'];
        unset($path['action']);
        // Laravel turns malformed JSON into empty input. An empty object is itself a valid USB Prep command.
        if ($request->isMethod('POST'))
            abort_unless(is_object(json_decode($request->getContent())), 422, 'Send a JSON object.');
        $data = $request->isMethod('POST') ? $request->json()->all() : $request->query();
        abort_if(array_intersect_key($path, $data), 422, 'Do not repeat path parameters.');

        return response()->json($api->run($action, $request->user(), $path + $data));
    }
}
