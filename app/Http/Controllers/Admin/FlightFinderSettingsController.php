<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\FlightSearch\SerpApiClient;
use App\Services\FlightSearch\SerpApiKeys;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Flight Finder settings (Admin and SuperAdmin; permission module.flight_finder_settings): the SerpApi main key
 * and the backup key that searches use when the main one has no searches left. Keys are stored encrypted and
 * never shown again in full: the page shows their last 4 characters.
 */
class FlightFinderSettingsController extends Controller
{
    public function edit(SerpApiKeys $keys)
    {
        $saved = [];
        foreach (array_keys(SerpApiKeys::LABELS) as $name) {
            $key = $keys->get($name);
            $saved[$name] = $key === null ? null : ['hint' => SerpApiKeys::hint($key)];
        }

        return view('admin.flight_finder.settings', ['saved' => $saved]);
    }

    public function update(Request $request, SerpApiKeys $keys, SerpApiClient $serp)
    {
        $format = ['nullable', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9_\-]+$/'];
        $data = $request->validate([
            'main_key'      => $format,
            'backup_key'    => $format,
            'remove_main'   => 'nullable|boolean',
            'remove_backup' => 'nullable|boolean',
        ], [
            'main_key.min'     => 'That is not a SerpApi key: copy the whole “Your Private API Key” (64 characters) from serpapi.com → Manage API key.',
            'backup_key.min'   => 'That is not a SerpApi key: copy the whole “Your Private API Key” (64 characters) from serpapi.com → Manage API key.',
            'main_key.regex'   => 'A SerpApi key has only letters and digits: check for spaces or other characters.',
            'backup_key.regex' => 'A SerpApi key has only letters and digits: check for spaces or other characters.',
        ]);

        $new = [];
        foreach ([SerpApiKeys::MAIN => 'main', SerpApiKeys::BACKUP => 'backup'] as $name => $field) {
            $typed = trim((string) ($data[$field . '_key'] ?? ''));
            $new[$name] = $request->boolean('remove_' . $field) ? null : ($typed !== '' ? $typed : $keys->get($name));
        }
        if ($new[SerpApiKeys::MAIN] !== null && $new[SerpApiKeys::MAIN] === $new[SerpApiKeys::BACKUP]) {
            throw ValidationException::withMessages(['backup_key' => 'The backup key is the same as the main key: use the key of a second SerpApi account.']);
        }

        foreach ($new as $name => $key) {
            SerpApiKeys::save($name, $key);
        }
        SerpApiClient::forgetAccounts();

        // check the saved keys at once (free: SerpApi's account check uses no search)
        $problems = [];
        foreach ($serp->accounts() as $name => $info) {
            if (empty($info['ok'])) {
                $problems[] = strtolower(SerpApiKeys::LABELS[$name]) . ': ' . (!empty($info['invalid'])
                    ? 'SerpApi refused it (' . $info['error'] . ')'
                    : 'could not be checked now (' . $info['error'] . ')');
            }
        }
        if ($problems) {
            toastr()->warning('Saved, but ' . implode('; ', $problems));
        } else {
            toastr()->success($new[SerpApiKeys::MAIN] === null && $new[SerpApiKeys::BACKUP] === null ? 'SerpApi keys removed.' : 'SerpApi keys saved.');
        }

        return redirect()->route('flight_finder.settings');
    }

    /** Searches left on each saved key (SerpApi's free account check), for the page. Counts only, no key. */
    public function check(SerpApiClient $serp)
    {
        $keys = [];
        foreach ($serp->accounts() as $name => $info) {
            $keys[$name] = array_intersect_key($info, array_flip(['ok', 'invalid', 'error', 'plan', 'searches_left', 'per_month', 'used', 'per_hour', 'hour_left']));
        }

        return response()->json(['keys' => $keys, 'checked_at' => now()->toIso8601String()]);
    }
}
