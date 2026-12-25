<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use App\Models\Cm;
use App\Models\Project;
use App\Models\Firmware;
use App\Models\Image;
use App\Models\Script;
use App\Models\Label;
use App\Http\Controllers\AddImageController;
use App\Services\ProjectActivator;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Legacy CRUD only. RouteServiceProvider enforces Sanctum, excludes stand
| tokens and requires read for GET. The versioned stand API and MCP share
| their own token boundary in routes/automation.php.
|
*/

/* Routes to list all information of a certain group */

Route::get('/cms', function (Request $request) {
    return Cm::orderBy('id')->get();
});

Route::get('/projects/{projectId}/cms', function (Request $request, $projectId) {
    return Cm::where('project_id', $projectId)->orderBy('id')->get()->toJson();
});

Route::get('/projects', function (Request $request) {
    return Project::with('scripts')->orderBy('name')->get();
});

Route::get('/images', function (Request $request) {
    return Image::orderBy('filename')->orderBy('id')->get();
});

Route::get('/firmware', function (Request $request) {
    return Firmware::all();
});

Route::get('/scripts', function (Request $request) {
    return Script::orderBy('name')->get();
});

Route::get('/labels', function (Request $request) {
    return Label::orderBy('name')->get();
});

/* Routes to add or update individual objects */

Route::post('/images', function (Request $request) {
    if ($request->user()->tokenCan('create'))
    {
        $c = new AddImageController;
        return $c->store($request);
    }
    else
    {
        App::abort(403, "API user lacks 'create' permission");
    }
});

Route::get('/images/{imageId}', function (Request $request, $imageId) {
    return Image::findOrFail($imageId);
});

Route::delete('/images/{imageId}', function (Request $request, $imageId) {
    if ($request->user()->tokenCan('delete'))
    {
        Image::findOrFail($imageId)->delete();
    }
    else
    {
        App::abort(403, "API user lacks 'delete' permission");
    }
});

Route::get('/projects/{projectId}', function (Request $request, $projectId) {
    return Project::with('scripts')->findOrFail($projectId);
});

/* Project fields can be changed one at a time; "scripts" is the full list of script ids to attach.
   Changing the active project rebuilds the EEPROM image the modules download. */
Route::patch('/projects/{projectId}', function (Request $request, $projectId) {
    if (!$request->user()->tokenCan('update'))
    {
        App::abort(403, "API user lacks 'update' permission");
    }

    $data = $request->validate([
        'name' => 'sometimes|string|max:255',
        'device' => 'sometimes|in:cm4',
        'storage' => 'sometimes|string|max:255',
        'image_id' => ['sometimes', 'nullable', Rule::exists('images', 'id')->whereNull('download_state')->whereNull('download_error')],   // not one still being fetched
        'label_id' => 'sometimes|nullable|exists:labels,id',
        'label_moment' => 'sometimes|in:never,preinstall,postinstall,firstboot',
        'eeprom_firmware' => 'sometimes|nullable|string|max:255',
        'eeprom_settings' => 'sometimes|nullable|string|max:2024',
        'verify' => 'sometimes|boolean',
        'os_check' => 'sometimes|boolean',
        'split_image' => 'sometimes|boolean',
        'reprovision' => 'sometimes|boolean',
        'mark_boots' => 'sometimes|integer|min:0|max:'.\App\Services\Sensor\ModuleMark::MAX_BOOTS,
        'scripts' => 'sometimes|array',
        'scripts.*' => 'integer|exists:scripts,id',
    ]);

    $project = Project::findOrFail($projectId);
    // printing after the OS check needs the OS check
    $moment = $data['label_moment'] ?? $project->label_moment;
    $check = array_key_exists('os_check', $data) ? (bool) $data['os_check'] : (bool) $project->os_check;
    if ($moment === 'firstboot' && !$check)
        return response()->json(['message' => 'label_moment firstboot needs os_check'], 422);
    // first-boot scripts run in the OS check: without it they would sit in the project unused
    $scriptIds = array_key_exists('scripts', $data) ? $data['scripts'] : $project->scripts()->pluck('scripts.id')->all();
    if (!$check && Script::whereIn('id', $scriptIds)->where('script_type', 'firstboot')->exists())
        return response()->json(['message' => 'firstboot scripts need os_check'], 422);
    $project->update(collect($data)->except('scripts')->all());
    if (array_key_exists('scripts', $data))
    {
        $project->scripts()->sync($data['scripts']);
    }
    if ($project->split_image && $project->image && $project->image->isReady())
        $project->image->queueSplit();   // the pieces copy (2.6.1)

    try
    {
        (new ProjectActivator)->refreshIfActive($project);
    }
    catch (\RuntimeException $e)
    {
        return response()->json(['message' => $e->getMessage()], 422);
    }

    return $project->load('scripts');
});

/* Scripts (upstream #55) */

$scriptRules = [
    'name' => 'required|string|max:255|unique:scripts,name',
    'script_type' => ['required', Rule::in(['preinstall', 'postinstall', 'firstboot'])],
    'priority' => 'sometimes|integer|min:0|max:1000',
    'bg' => 'sometimes|boolean',
    'script' => 'required|string',
];

Route::post('/scripts', function (Request $request) use ($scriptRules) {
    if (!$request->user()->tokenCan('create'))
    {
        App::abort(403, "API user lacks 'create' permission");
    }

    $data = $request->validate($scriptRules);
    return response()->json(Script::create($data + ['priority' => 50, 'bg' => false]), 201);
});

Route::get('/scripts/{scriptId}', function (Request $request, $scriptId) {
    return Script::findOrFail($scriptId);
});

Route::patch('/scripts/{scriptId}', function (Request $request, $scriptId) use ($scriptRules) {
    if (!$request->user()->tokenCan('update'))
    {
        App::abort(403, "API user lacks 'update' permission");
    }

    $script = Script::findOrFail($scriptId);
    $rules = $scriptRules;
    $rules['name'] = ['sometimes', 'string', 'max:255', Rule::unique('scripts', 'name')->ignore($script->id)];
    $rules['script_type'] = ['sometimes', Rule::in(['preinstall', 'postinstall', 'firstboot'])];
    $rules['script'] = 'sometimes|string';
    $script->update($request->validate($rules));
    return $script;
});

Route::delete('/scripts/{scriptId}', function (Request $request, $scriptId) {
    if (!$request->user()->tokenCan('delete'))
    {
        App::abort(403, "API user lacks 'delete' permission");
    }

    $script = Script::findOrFail($scriptId);
    if ($script->projects()->count())
    {
        return response()->json(['message' => "Script is used by projects: ".$script->projects()->pluck('name')->implode(', ')], 409);
    }
    $script->delete();
    return response()->json(['deleted' => $script->id]);
});
