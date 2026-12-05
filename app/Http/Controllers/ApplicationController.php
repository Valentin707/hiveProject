<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Services\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\ClientRepository;
use RuntimeException;

class ApplicationController extends Controller
{
    public function __construct(private readonly ClientRepository $clientRepository) {}

    public function index(): Response
    {
        $applications = Application::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $oauthClients = Client::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()
            ->view('applications.index', compact('applications', 'oauthClients'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            ...$this->rules(),
            'auto_generate_client' => ['nullable', 'boolean'],
            'redirect_uri' => ['nullable', 'url:http,https', 'max:255'],
        ]);

        $autoGenerateClient = $request->boolean('auto_generate_client');
        $redirectUri = ($validated['redirect_uri'] ?? null) ?: rtrim($validated['url'], '/').'/auth/callback';
        $generatedCredentials = null;

        DB::transaction(function () use ($validated, $autoGenerateClient, $redirectUri, &$generatedCredentials): void {
            $application = Application::query()->create([
                'name' => $validated['name'],
                'url' => $validated['url'],
                'health_check_url' => $validated['health_check_url'] ?? null,
                'description' => $validated['description'] ?? null,
                'sort_order' => $validated['sort_order'],
            ]);
            $application->forceFill([
                'is_active' => $validated['is_active'],
                'oauth_client_id' => $autoGenerateClient ? null : ($validated['oauth_client_id'] ?? null),
            ])->save();

            if ($autoGenerateClient) {
                $client = $this->clientRepository->createAuthorizationCodeGrantClient(
                    $application->name,
                    [$redirectUri],
                );

                $application->forceFill(['oauth_client_id' => $client->getKey()])->save();
                $generatedCredentials = $this->credentials($client, $redirectUri);
            }
        });

        if ($generatedCredentials !== null) {
            $request->session()->flash('generated_oauth_credentials', $generatedCredentials);
        }

        return to_route('applications.index')->with('status', 'Satellite application registered.');
    }

    public function rotateSecret(Request $request, Application $application): RedirectResponse
    {
        $linkedClient = $application->oauth_client_id
            ? $this->clientRepository->find($application->oauth_client_id)
            : null;

        $redirectUris = $linkedClient?->redirect_uris ?? [];
        $redirectUri = $redirectUris[0] ?? rtrim($application->url, '/').'/auth/callback';
        $client = $linkedClient && ! $linkedClient->revoked ? $linkedClient : null;

        $credentials = DB::transaction(function () use ($application, $client, $redirectUri): array {
            if ($client === null) {
                $client = $this->clientRepository->createAuthorizationCodeGrantClient(
                    $application->name,
                    [$redirectUri],
                );

                $application->forceFill(['oauth_client_id' => $client->getKey()])->save();
            } elseif (! $this->clientRepository->regenerateSecret($client)) {
                throw new RuntimeException('The Passport client secret could not be rotated.');
            }

            return $this->credentials($client, $redirectUri);
        });

        $request->session()->flash('generated_oauth_credentials', $credentials);
        SecurityLogger::log('admin.oauth_secret_rotated', "Rotated the OAuth client secret for {$application->name}.", 'warning', $request->user(), [
            'application_id' => $application->getKey(),
            'application_name' => $application->name,
            'client_id' => $credentials['client_id'],
        ]);

        return to_route('applications.index')->with(
            'status',
            'OAuth client credentials generated. Update the linked sub-application environment immediately.',
        );
    }

    public function update(Request $request, Application $application): RedirectResponse
    {
        $validated = $request->validate($this->rules());
        $application->fill([
            'name' => $validated['name'],
            'url' => $validated['url'],
            'health_check_url' => $validated['health_check_url'] ?? null,
            'description' => $validated['description'] ?? null,
            'sort_order' => $validated['sort_order'],
        ])->forceFill([
            'is_active' => $validated['is_active'],
            'oauth_client_id' => $validated['oauth_client_id'] ?? null,
        ])->save();

        return to_route('applications.index')->with('status', 'Satellite application updated.');
    }

    public function destroy(Application $application): RedirectResponse
    {
        $application->delete();

        return to_route('applications.index')->with('status', 'Satellite application removed.');
    }

    public function toggle(Application $application): RedirectResponse
    {
        $application->forceFill(['is_active' => ! $application->is_active])->save();

        return to_route('applications.index')->with(
            'status',
            $application->is_active ? 'Satellite application activated.' : 'Satellite application deactivated.',
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'url:http,https', 'max:255'],
            'health_check_url' => ['nullable', 'url:http,https', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['required', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'oauth_client_id' => ['nullable', 'string', 'exists:oauth_clients,id'],
        ];
    }

    /**
     * @return array{client_id: string, plain_secret: string, redirect_uri: string}
     */
    private function credentials(PassportClient $client, string $redirectUri): array
    {
        if ($client->plainSecret === null) {
            throw new RuntimeException('Passport did not expose the generated client secret.');
        }

        return [
            'client_id' => (string) $client->getKey(),
            'plain_secret' => $client->plainSecret,
            'redirect_uri' => $redirectUri,
        ];
    }
}
