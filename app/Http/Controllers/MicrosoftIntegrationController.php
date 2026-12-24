<?php

namespace App\Http\Controllers;

use App\Exceptions\MicrosoftGraphException;
use App\Models\UserEmailConnection;
use App\Services\MicrosoftGraphService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MicrosoftIntegrationController extends Controller
{
    public function __construct(private MicrosoftGraphService $graph) {}

    public function connect(Request $request): RedirectResponse
    {
        if (! $this->graph->configured()) {
            return redirect()->route('profile.show')->with('error', 'Microsoft 365 is not set up on this server yet. Ask the person who looks after the system to add the Microsoft app details.');
        }

        $state = $this->graph->newState();
        $request->session()->put('microsoft_oauth_state', $state);
        $request->session()->put('microsoft_oauth_return', $this->safeReturn($request->query('return')));

        return redirect()->away($this->graph->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $return = $this->safeReturn($request->session()->pull('microsoft_oauth_return'));
        $expected = $request->session()->pull('microsoft_oauth_state');

        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->to($return)->with('error', 'The Microsoft sign-in could not be verified. Please try connecting again.');
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->to($return)->with('error', 'Microsoft sign-in was cancelled.');
        }

        try {
            $connection = $this->graph->connect($request->user(), (string) $request->query('code'));
        } catch (MicrosoftGraphException $e) {
            return redirect()->to($return)->with('error', $e->getMessage());
        }

        activity()->causedBy($request->user())->performedOn($connection)->log('microsoft_connected');

        return redirect()->to($return)->with('success', 'Microsoft 365 is connected.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $connection = UserEmailConnection::query()
            ->where('user_id', $request->user()->id)
            ->where('provider', 'microsoft')
            ->first();

        if ($connection) {
            activity()->causedBy($request->user())->performedOn($connection)->log('microsoft_disconnected');
            $connection->delete();
        }

        return back()->with('success', 'Microsoft 365 has been disconnected.');
    }

    private function safeReturn(mixed $return): string
    {
        if (! is_string($return) || $return === '' || ! str_starts_with($return, '/') || str_starts_with($return, '//')) {
            return route('profile.show');
        }

        return $return;
    }
}
