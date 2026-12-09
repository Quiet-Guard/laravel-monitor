<?php

namespace QuietGuard\LaravelMonitor\Http;

use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Psr\Log\LoggerInterface;
use QuietGuard\Monitor\Config;
use QuietGuard\Monitor\Support\Cut;
use QuietGuard\Monitor\Support\ValueRedactor;
use Throwable;

class Transport
{
    /**
     * Context marker so the client's own failure logs are never re-captured by
     * the log collector (which would cause a feedback loop).
     */
    public const INTERNAL = '__monitor';

    /** Taille de morceau demandée au serveur, qui peut la relever (1 000 morceaux au plus). */
    public const BACKUP_PART_SIZE = 67_108_864;

    public function __construct(
        private readonly ?string $url,
        private readonly ?string $key,
        private readonly int $timeout,
        private readonly LoggerInterface $logger,
        // Value masking is the last thing that happens to a payload. Doing it
        // here rather than in each builder means a field added later cannot be
        // forgotten: whatever reaches the wire has been through it. Null keeps
        // the previous behaviour for anyone constructing this by hand.
        private readonly ?ValueRedactor $redactor = null,
    ) {}

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    /**
     * Masque les valeurs par leur FORME, où qu'elles soient.
     *
     * Publique, parce qu'il faut pouvoir l'appeler AVANT que la charge puisse
     * être sérialisée quelque part. Le masquage se faisait ici seulement, donc
     * sur le fil : avec MONITOR_QUEUE actif, les adresses e-mail, les IBAN et
     * les numéros de carte que ce redacteur existe pour arrêter atterrissaient
     * en clair dans la table jobs du client, et définitivement dans
     * failed_jobs, à l'intérieur de sa propre base et de ses sauvegardes.
     *
     * Appelé deux fois, il ne fait rien la seconde : « [redacted:email] » ne
     * contient plus d'adresse. La garantie que porte le commentaire de $redactor,
     * « tout ce qui atteint le fil est passé par là », reste donc entière.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function redact(array $payload): array
    {
        // La borne vient APRÈS le masquage, et c'est l'ordre qui compte :
        // masquer REMPLACE une valeur par une étiquette plus longue, donc une
        // charge coupée avant pouvait repasser au-dessus de la limite du
        // serveur et se faire refuser par le même 422 silencieux que la
        // troncature existe pour empêcher. Un message de numéros coupé à 8192
        // en ressortait à plus de douze mille.
        // Et une borne AVANT aussi (Cut::before) : un message coupé à sa
        // limite avant le masquage laissait partir en clair la moitié d'un
        // jeton à cheval sur la coupe, donc la coupe d'avant est molle, sur
        // un blanc, et un contexte que le serveur remplacera de toute façon
        // n'est pas analysé en entier.
        // Et d'abord Cut::plain : un octet hors UTF-8 (une liaison SQL
        // binaire) faisait échouer l'encodage JSON, donc le rapport, le job
        // ou le lot de cinq cents lignes de log partait entier ou pas du
        // tout, sans un mot ; un UploadedFile du corps de la requête rendait
        // le job impossible à sérialiser. Le masquage lit ensuite de l'UTF-8.
        $payload = Cut::before(Cut::plain($payload));

        return Cut::payload($this->redactor?->redactAll($payload) ?? $payload);
    }

    /**
     * Send an exception payload to the monitor server.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload): bool
    {
        return $this->post('/api/v1/ingest', $this->redact($payload), 'exception');
    }

    /**
     * Send a batch of log entries to the monitor server.
     *
     * @param  array<int, array<string, mixed>>  $logs
     */
    public function sendLogs(array $logs): bool
    {
        if ($logs === []) {
            return true;
        }

        return $this->post('/api/v1/logs', $this->redact(['logs' => $logs]), 'logs');
    }

    /**
     * Send the project's dependency snapshot to the monitor server.
     *
     * @param  array<int, array<string, mixed>>  $packages
     */
    public function sendDependencies(array $packages): bool
    {
        if ($packages === []) {
            return false;
        }

        return $this->post('/api/v1/dependencies', ['packages' => $packages], 'dependencies');
    }

    /**
     * Send one performance summary, already aggregated, normalised and masked.
     * Short delays on purpose: this runs once a minute, sometimes at the end
     * of a web request, and our slowness must not become the customer's.
     *
     * @param  array<string, mixed>  $payload
     * @return int|null the HTTP status, null when nothing answered
     */
    public function sendPerformance(array $payload): ?int
    {
        $url = $this->baseUrl().'/api/v1/performance';

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return null;
        }

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->connectTimeout(0.5)
                ->timeout(2)
                ->withToken($this->key)
                ->post($url, $payload);

            $this->lastError = $response->successful() ? null : $this->explain($response, $url);

            return $response->status();
        } catch (Throwable $e) {
            $this->lastError = "Could not reach {$url}: ".$e->getMessage();

            return null;
        }
    }

    /**
     * Ping a scheduled-task heartbeat (auto-registers on first ping).
     */
    public function ping(string $slug): bool
    {
        return $this->post('/api/v1/heartbeats/'.rawurlencode($slug), [], 'heartbeat');
    }

    /**
     * Ping a heartbeat the SDK declared by itself, saying what it is and how
     * often it comes so the server arms it on its first ping.
     *
     * @param  array{kind: string, period: int, grace: int, queue?: string, lag_ms?: int}  $meta
     */
    public function pingAuto(string $slug, array $meta): bool
    {
        return $this->post('/api/v1/heartbeats/'.rawurlencode($slug), ['auto' => true, ...$meta], 'heartbeat');
    }

    /**
     * Fetch the team's encryption key material (public key + wrapped private key
     * + salt) for backup sealing / restoring.
     *
     * @return array<string, mixed>|null
     */
    public function getEncryptionKey(): ?array
    {
        $url = $this->baseUrl().'/api/v1/encryption-key';

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return null;
        }

        try {
            $response = Http::acceptJson()
                ->timeout($this->timeout)
                ->withToken($this->key)
                ->get($url);

            if ($response->successful()) {
                $this->lastError = null;

                return $response->json();
            }

            // The server answers a different sentence for each of these, and
            // all four used to arrive at the caller as one null: encryption
            // never enabled (404), a key that is not this project's (401), a
            // plan without backups (403), a URL that is not the server (404
            // again, from somebody else's application). The caller then told
            // the reader to go and enable encryption, which fixes three of them
            // not at all.
            $this->lastError = $this->explain($response, $url);

            return null;
        } catch (Throwable $e) {
            $this->lastError = "Could not reach {$url}: ".$e->getMessage();

            $this->logger->warning('Quiet Guard: failed to fetch encryption key', [
                'error' => $e->getMessage(),
                'url' => $url,
                self::INTERNAL => true,
            ]);

            return null;
        }
    }

    /** The server's own words about the last call that failed; null after a success. */
    private ?string $lastError = null;

    /** The JSON body of the last accepted post, so a caller can read `stored`. */
    private ?array $lastAccepted = null;

    /**
     * La clé est la seule chose que nous ne pouvons pas deviner.
     *
     * L'adresse en est une, depuis que le coeur la remplit avec le service
     * hébergé. Exiger les deux refusait une installation à laquelle il ne
     * manquait rien d'irremplaçable, sous un message qui accusait la clé.
     */
    private function isConfigured(): bool
    {
        return filled($this->key);
    }

    /**
     * La racine du serveur, normalisée par le coeur et par lui seul.
     *
     * Chaque méthode ci-dessous ajoute son propre /api/v1/..., donc une adresse
     * qui finit déjà par /api/v1 produit /api/v1/api/v1/... et répond 404 à
     * tout. Ce n'est pas une hypothèse : « l'URL de base de votre serveur » et
     * « le point d'entrée d'ingestion » se lisent comme la même chose, le
     * dashboard affiche l'adresse de l'API, et l'échec qui suit est silencieux
     * et ressemble à une mauvaise clé. Il a coûté une soirée à une vraie
     * installation.
     *
     * La règle vit dans QuietGuard\Monitor\Config et nulle part ailleurs.
     * Écrite ici en second, elle aurait divergé de celle du coeur au premier
     * changement, ce qui est exactement ce que le commentaire de Cut décrit.
     */
    private function baseUrl(): string
    {
        return Config::normaliseUrl($this->url);
    }

    /**
     * What went wrong, in terms the reader can act on.
     *
     * The server writes a specific sentence for every rejection it can explain,
     * and every one of them used to be thrown away and replaced by a guess at
     * the caller. The status and the address matter as much as the sentence: a
     * 404 says the URL is wrong, a 401 says the key is, and telling the reader
     * to "check MONITOR_URL / MONITOR_KEY" says neither.
     */
    private function explain(Response $response, string $url): string
    {
        $message = is_string($m = $response->json('message')) ? trim($m) : '';

        return $message !== ''
            ? "HTTP {$response->status()} from {$url}: {$message}"
            : "HTTP {$response->status()} from {$url}";
    }

    /**
     * Upload an already-encrypted backup blob.
     *
     * @return array<string, mixed>|null the created backup metadata, or null on failure
     */
    public function uploadBackup(string $type, ?string $name, string $filePath): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $request = Http::acceptJson()
                ->timeout(max($this->timeout, 120))
                ->withToken($this->key)
                ->attach('file', fopen($filePath, 'rb'), basename($filePath));

            $response = $request->post($this->baseUrl().'/api/v1/backups', array_filter([
                'type' => $type,
                'name' => $name,
            ]));

            if ($response->successful()) {
                $this->lastError = null;

                return $response->json();
            }

            // Keep what the server said. A 422 names the field it refused and a
            // 413 names the quota, and both used to be replaced by a guess at
            // the caller ("check MONITOR_URL / MONITOR_KEY and your storage
            // quota") that is wrong for every rejection the server can explain.
            $this->lastError = $this->explain($response, $this->baseUrl().'/api/v1/backups');

            return null;
        } catch (Throwable $e) {
            $this->lastError = 'Could not reach '.$this->baseUrl().'/api/v1/backups: '.$e->getMessage();

            $this->logger->warning('Quiet Guard: failed to upload backup', [
                'error' => $e->getMessage(),
                self::INTERNAL => true,
            ]);

            return null;
        }
    }

    /**
     * What the server said about the last upload it refused, when it said
     * anything: null for a transport failure, where there is nothing to quote.
     */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Whether the server kept the last exception or log batch it accepted.
     * Over the monthly quota it still answers 202, with `stored: false`.
     */
    public function lastStored(): bool
    {
        return ($this->lastAccepted['stored'] ?? true) !== false;
    }

    /**
     * The backups this project already holds, newest first.
     *
     * The endpoint has existed since the vault shipped and no client could
     * reach it: a customer who lost the id printed at upload had the dashboard
     * and nothing else, from a command-line tool. It is also what makes
     * rotation possible at all, since deleting the oldest requires knowing
     * which ones there are.
     *
     * @return array<int, array<string, mixed>>|null null on any failure, never an empty list
     */
    public function listBackups(): ?array
    {
        $url = $this->baseUrl().'/api/v1/backups';

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return null;
        }

        try {
            $response = Http::acceptJson()
                ->timeout($this->timeout)
                ->withToken($this->key)
                ->get($url);

            if ($response->successful()) {
                $this->lastError = null;

                return (array) $response->json('backups', []);
            }

            $this->lastError = $this->explain($response, $url);

            return null;
        } catch (Throwable $e) {
            $this->lastError = "Could not reach {$url}: ".$e->getMessage();

            return null;
        }
    }

    /**
     * Delete one backup, blob and row.
     *
     * The server refuses with 500 rather than 204 when the blob survives the
     * attempt, which is the honest answer and the one rotation must respect:
     * dropping a row whose ciphertext is still on disk would leave the customer
     * paying for bytes nothing can name.
     */
    public function deleteBackup(string $id): bool
    {
        $url = $this->baseUrl().'/api/v1/backups/'.$id;

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return false;
        }

        try {
            $response = Http::acceptJson()
                ->timeout($this->timeout)
                ->withToken($this->key)
                ->delete($url);

            if ($response->successful()) {
                $this->lastError = null;

                return true;
            }

            $this->lastError = $this->explain($response, $url);

            return false;
        } catch (Throwable $e) {
            $this->lastError = "Could not reach {$url}: ".$e->getMessage();

            return false;
        }
    }

    /** True quand le serveur ne connaît pas la route demandée (un serveur plus ancien) : on se replie. */
    private bool $lastUnsupported = false;

    private ?int $lastStatus = null;

    public function lastUnsupported(): bool
    {
        return $this->lastUnsupported;
    }

    /** Le statut HTTP du dernier appel, null quand rien n'a répondu. */
    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    /**
     * Un appel JSON au serveur, sous la clé du projet. Un 409 (équipe occupée,
     * envoi encore en ouverture) est attendu puis rejoué, trois fois au plus.
     *
     * Avec $retryTransport, une erreur de transport ou un 5xx est aussi
     * rejoué trois fois, après 1, 2 puis 4 secondes : un incident réseau
     * après des gigaoctets envoyés ne doit pas perdre l'envoi. lastError ne
     * nomme alors que l'hôte, jamais une adresse.
     *
     * @param  array<string, mixed>|null  $json
     */
    private function call(string $method, string $path, ?array $json = null, bool $retryTransport = false): ?Response
    {
        $this->lastUnsupported = false;
        $this->lastStatus = null;

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return null;
        }

        $url = $this->baseUrl().'/api/v1'.$path;

        $transportTries = 0;

        try {
            for ($try = 0; ; $try++) {
                $request = Http::acceptJson()->timeout(max($this->timeout, 120))->withToken($this->key);

                try {
                    $response = $request->send($method, $url, $json === null ? [] : ['json' => $json]);
                } catch (Throwable $e) {
                    if (! $retryTransport || $transportTries >= 3) {
                        throw $e;
                    }

                    Sleep::for(2 ** $transportTries++)->seconds();

                    continue;
                }

                if ($retryTransport && $response->serverError() && $transportTries < 3) {
                    Sleep::for(2 ** $transportTries++)->seconds();

                    continue;
                }

                if ($response->status() !== 409 || $try >= 3) {
                    break;
                }

                Sleep::for(min(10, max(1, (int) $response->header('Retry-After'))))->seconds();
            }
        } catch (Throwable $e) {
            $this->lastError = $retryTransport
                ? "Could not reach {$this->baseHost()}."
                : "Could not reach {$url}: ".$e->getMessage();

            return null;
        }

        $this->lastStatus = $response->status();
        $this->lastError = $response->successful() ? null : $this->explain($response, $url);

        return $response;
    }

    /**
     * Le corps JSON d'une réponse réussie, ou null : un 2xx dont le corps est un
     * scalaire, n'est pas du JSON, ou manque une clé que l'appelant lit, ne doit
     * jamais faire lever une TypeError ou un « undefined index » dans
     * l'application hôte. Chaque clé exigée porte son type (string, int, array).
     *
     * @param  array<string, 'string'|'int'|'array'>  $required
     * @return array<string, mixed>|null
     */
    private function jsonArray(Response $response, array $required = []): ?array
    {
        if (! $response->successful()) {
            return null;
        }

        $body = $response->json();

        if (is_array($body)) {
            foreach ($required as $key => $type) {
                $value = $body[$key] ?? null;

                if (! match ($type) {
                    'string' => is_string($value) && $value !== '',
                    'int' => is_int($value) && $value > 0,
                    default => is_array($value),
                }) {
                    $body = null;

                    break;
                }
            }
        }

        if (! is_array($body)) {
            $this->lastError = "Unexpected answer from {$this->baseHost()} (HTTP {$response->status()}).";

            return null;
        }

        return $body;
    }

    private function baseHost(): string
    {
        return (string) parse_url($this->baseUrl(), PHP_URL_HOST);
    }

    /**
     * Ouvre un envoi par morceaux. Null avec lastUnsupported() quand le
     * serveur ne sait pas le faire (404, 405) ou n'a pas de stockage (503) :
     * l'appelant retombe alors sur uploadBackup().
     *
     * @return array<string, mixed>|null id, part_size, parts, urls, expires_at
     */
    public function startBackupUpload(string $type, ?string $name, int $sizeBytes, string $checksum, int $partSize): ?array
    {
        $response = $this->call('POST', '/backups/uploads', array_filter([
            'type' => $type,
            'name' => $name,
            'size_bytes' => $sizeBytes,
            'checksum' => $checksum,
            'part_size' => $partSize,
        ], static fn (mixed $v): bool => $v !== null));

        if ($response === null) {
            return null;
        }

        if (in_array($response->status(), [404, 405, 503], true)) {
            $this->lastUnsupported = true;
        }

        return $this->jsonArray($response, ['id' => 'string', 'part_size' => 'int', 'parts' => 'int', 'urls' => 'array']);
    }

    /**
     * De nouvelles adresses signées pour ces morceaux.
     *
     * @param  list<int>  $parts
     * @return array<int|string, string>|null
     */
    public function backupPartUrls(string $id, array $parts): ?array
    {
        $response = $this->call('POST', '/backups/uploads/'.rawurlencode($id).'/parts', ['parts' => array_values($parts)], retryTransport: true);

        return $response === null ? null : ($this->jsonArray($response, ['urls' => 'array'])['urls'] ?? null);
    }

    /**
     * Envoie UN morceau du fichier chiffré, tel quel, à son adresse signée.
     *
     * Rend l'ETag comme le stockage l'a écrit, guillemets compris. L'adresse
     * porte la signature : elle n'entre jamais dans lastError() ni dans un
     * journal, seulement l'hôte et le statut. Le message d'une exception de
     * transport la contient, donc il n'est jamais repris non plus.
     */
    public function putBackupPart(string $url, string $filePath, int $offset, int $length): ?string
    {
        $this->lastStatus = null;
        $host = (string) parse_url($url, PHP_URL_HOST);
        $handle = @fopen($filePath, 'rb');

        if ($handle === false) {
            $this->lastError = 'Could not read the encrypted backup file.';

            return null;
        }

        try {
            // Un flux borné : le morceau n'est jamais chargé en mémoire.
            $body = new LimitStream(Utils::streamFor($handle), $length, $offset);
            $response = Http::timeout(max($this->timeout, 600))
                ->withBody($body, 'application/octet-stream')
                ->put($url);
        } catch (Throwable) {
            $this->lastError = "Could not reach {$host}.";

            return null;
        } finally {
            // Guzzle a pu fermer la ressource avec son flux : fclose() sur une
            // ressource fermée lève une TypeError que @ ne retient pas.
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $this->lastStatus = $response->status();

        if (! $response->successful() || ! filled($etag = $response->header('ETag'))) {
            $this->lastError = $response->successful()
                ? "No ETag from {$host}."
                : "HTTP {$response->status()} from {$host} while sending a part.";

            return null;
        }

        $this->lastError = null;

        return $etag;
    }

    /**
     * @param  list<array{part: int, etag: string}>  $parts
     * @return array<string, mixed>|null the created backup metadata
     */
    public function completeBackupUpload(string $id, array $parts): ?array
    {
        $response = $this->call('POST', '/backups/uploads/'.rawurlencode($id).'/complete', ['parts' => $parts], retryTransport: true);

        return $response === null ? null : $this->jsonArray($response, ['id' => 'string']);
    }

    public function abortBackupUpload(string $id): bool
    {
        return $this->call('DELETE', '/backups/uploads/'.rawurlencode($id))?->successful() === true;
    }

    /**
     * @return array<string, mixed>|null url, checksum, size_bytes, expires_at
     */
    public function backupDownloadUrl(string $id): ?array
    {
        $response = $this->call('GET', '/backups/'.rawurlencode($id).'/download-url');

        if ($response === null) {
            return null;
        }

        $this->lastUnsupported = in_array($response->status(), [404, 405], true);

        return $this->jsonArray($response, ['url' => 'string', 'checksum' => 'string']);
    }

    /**
     * Télécharge depuis l'adresse que le serveur a donnée. La clé du projet
     * ne part que vers l'hôte de MONITOR_URL, jamais vers le stockage.
     */
    public function downloadBackupFrom(string $url, string $destPath): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ours = strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST));

        try {
            $request = Http::timeout(max($this->timeout, 600))->withOptions(['sink' => $destPath]);

            if ($host !== '' && $host === $ours && $this->isConfigured()) {
                $request = $request->withToken($this->key);
            }

            $response = $request->get($url);
        } catch (Throwable) {
            $this->lastError = "Could not reach {$host}.";

            return false;
        }

        $this->lastError = $response->successful() ? null : "HTTP {$response->status()} from {$host}.";

        return $response->successful();
    }

    /**
     * Download an encrypted backup blob to a local path.
     */
    public function downloadBackup(string $id, string $destPath): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout(max($this->timeout, 120))
                ->withToken($this->key)
                ->withOptions(['sink' => $destPath])
                ->get($this->baseUrl().'/api/v1/backups/'.$id);

            return $response->successful();
        } catch (Throwable $e) {
            $this->logger->warning('Quiet Guard: failed to download backup', [
                'error' => $e->getMessage(),
                self::INTERNAL => true,
            ]);

            return false;
        }
    }

    /**
     * Never throws: monitoring must not break the host application.
     *
     * @param  array<string, mixed>  $payload
     */
    private function post(string $path, array $payload, string $kind): bool
    {
        $url = $this->baseUrl().$path;

        if (! $this->isConfigured()) {
            $this->lastError = 'MONITOR_KEY is empty.';

            return false;
        }

        try {
            $response = Http::asJson()
                ->timeout($this->timeout)
                ->withToken($this->key)
                ->acceptJson()
                ->post($url, $payload);

            if ($response->successful()) {
                $this->lastError = null;
                $this->lastAccepted = (array) $response->json();

                return true;
            }

            $this->lastError = $this->explain($response, $url);

            // A refusal the server took the trouble to explain is worth a line
            // in the customer's own log: a 402 during dunning, a 403 on a plan
            // gate and a 422 on a field are all invisible otherwise, and the
            // exception path is the one place nobody is watching a console.
            $this->logger->warning("Quiet Guard: {$kind} refused", [
                'error' => $this->lastError,
                self::INTERNAL => true,
            ]);

            return false;
        } catch (Throwable $e) {
            $this->lastError = "Could not reach {$url}: ".$e->getMessage();

            $this->logger->warning("Quiet Guard: failed to send {$kind}", [
                'error' => $e->getMessage(),
                'url' => $url,
                self::INTERNAL => true,
            ]);

            return false;
        }
    }
}
