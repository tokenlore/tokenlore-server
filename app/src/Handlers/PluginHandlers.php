<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Audit;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Devices\BadCodeException;
use Tokenlore\Devices\Pairing;
use Tokenlore\Devices\PredecessorQuestion;
use Tokenlore\Devices\ProofReused;
use Tokenlore\Devices\SourceTaken;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Protocol\Limits;
use Tokenlore\Protocol\Signature;
use Tokenlore\Protocol\Validator;

// Plugin routes without a session (internal/httpapi/device_handlers.go): pairing, CA fetch and server identifier.
// The data intake (POST /api/plugin/ingest) lives in its own class.
final class PluginHandlers
{
    /**
     * Features in GET /api/plugin/info (protocol/doc.md, "Server ID"). predecessor: pairing accepts
     * predecessor_source and predecessor_answer and asks about the predecessor. request_details: the data intake
     * accepts the new fields of the request line, and error lines (kind error).
     */
    public const FEATURES = ['predecessor', 'request_details'];

    /** Valid values of predecessor_answer, written exactly like this. */
    private const PREDECESSOR_ANSWERS = ['same', 'new', 'later'];

    private function __construct(
        private readonly Pairing $pairing,
        private readonly ServerSettings $settings,
        private readonly Closure $clock,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @param (callable(): int)|null $clock Unix seconds (default: time())
     * @param Audit|null $audit security log (default: error_log)
     */
    public static function register(Router $router, Middleware $mw, Pairing $pairing, ServerSettings $settings, ?callable $clock = null, ?Audit $audit = null): void
    {
        $h = new self($pairing, $settings, $clock === null ? time(...) : Closure::fromCallable($clock), $audit ?? new Audit());
        $router->add('POST', '/api/plugin/pair', Middleware::chain($h->pair(...), $mw->limitIp('pair'), $mw->jsonOnly(), $mw->maxBody(4096)));
        // Public, so that the plugin can compare the fingerprint before pairing; the IP limit applies before every access.
        $router->add('GET', '/api/plugin/ca', Middleware::chain($h->ca(...), $mw->limitIp('ca')));
        // Public, so that the plugin can build device_source from server_id before pairing; IP limit as for the CA fetch.
        $router->add('GET', '/api/plugin/info', Middleware::chain($h->info(...), $mw->limitIp('info')));
    }

    /**
     * Identifier of the server, oldest accepted plugin version and features beyond the basic form of the protocol
     * (FEATURES). All public: server_id is worthless without the computer's identifier, minimum version and features
     * are in the code.
     *
     * @param array<string,string> $params
     */
    private function info(Request $r, array $params): Response
    {
        return Response::json(200, [
            'server_id' => $this->settings->serverId(),
            'min_plugin_version' => Limits::MIN_PLUGIN_VERSION,
            'features' => self::FEATURES,
        ]);
    }

    /**
     * Pairing per the "Pairing" section in protocol/doc.md. Check order: shape of the body (400), plugin version
     * (400, too old 426 before any further check, the code stays valid), then the remaining fields (400), including the
     * proof of possession sign_public_key_proof directly after the signing key and before redeeming the code. Every
     * field error names the field in path, never a value from the body.
     *
     * @param array<string,string> $params
     */
    private function pair(Request $r, array $params): Response
    {
        $text = ['code', 'device_name', 'os', 'arch', 'device_source', 'plugin_version', 'sign_public_key', 'sign_public_key_proof'];
        [$v, , $field] = StrictJson::decode($r->body, array_fill_keys($text, 'string')
            + ['device_name_explicit' => 'bool', 'sign_public_keys_previous' => 'string[]',
                'predecessor_source' => 'string', 'predecessor_answer' => 'string']);
        $bad = static fn(string $msg, string $path): Response => Response::json(400, ['error' => $msg, 'path' => $path]);
        if ($v === null) {
            return $field === '' ? Response::error(400, 'Invalid request') : $bad('Invalid request', $field);
        }
        $req = array_merge(array_fill_keys($text, ''), $v);
        // If the field is missing (older plugin), the name counts as not explicitly chosen.
        $explicit = ($v['device_name_explicit'] ?? false) === true;
        if (preg_match(Limits::VERSION_PATTERN, $req['plugin_version']) !== 1) {
            return $bad('Invalid plugin version', 'plugin_version');
        }
        if (Validator::pluginOutdated($req['plugin_version'])) {
            return Response::json(426, ['error' => 'plugin_outdated', 'min_plugin_version' => Limits::MIN_PLUGIN_VERSION]);
        }
        if (preg_match('/^[0-9]{6}\z/', $req['code']) !== 1) {
            return $bad('Code must be 6 digits', 'code');
        }
        if (!Validator::deviceName($req['device_name'])) {
            return $bad(sprintf('Invalid device name (1 to %d characters, no control or format characters)', Limits::MAX_DEVICE_NAME), 'device_name');
        }
        if (!in_array($req['os'], ['windows', 'linux', 'darwin'], true)) {
            return $bad('Invalid operating system', 'os');
        }
        if (!in_array($req['arch'], ['amd64', 'arm64'], true)) {
            return $bad('Invalid architecture', 'arch');
        }
        if (!Validator::deviceSource($req['device_source'])) {
            return $bad('Invalid device ID (64 lowercase hex characters)', 'device_source');
        }
        $signKey = Validator::signKey($req['sign_public_key']);
        if ($signKey === null) {
            return $bad('Invalid signing key (Base64, 32 bytes)', 'sign_public_key');
        }
        // Proof of possession before every use of the key: whoever only knows someone else's public key
        // cannot report it as their own and thus lock out the real device. The server_id in the proof prevents a proof
        // intercepted on another server from being valid here. It does not protect against a fake server that reports this
        // server_id; against that the newest valid proof wins (Pairing::redeem).
        if (!Signature::verifyPairProof($this->settings->serverId(), $req['code'], $req['sign_public_key_proof'], $signKey)) {
            return $bad('Proof of possession for the signing key is missing or does not match', 'sign_public_key_proof');
        }
        $previous = $v['sign_public_keys_previous'] ?? [];
        if (count($previous) > Limits::MAX_SIGN_KEYS_PREVIOUS) {
            return $bad(sprintf('Too many previous signing keys (at most %d)', Limits::MAX_SIGN_KEYS_PREVIOUS), 'sign_public_keys_previous');
        }
        $previousRaw = [];
        foreach ($previous as $i => $p) {
            $raw = Validator::signKey($p);
            if ($raw === null) {
                return $bad('Invalid signing key (Base64, 32 bytes)', "sign_public_keys_previous[$i]");
            }
            $previousRaw[] = $raw;
        }
        // Predecessor (optional): an existing value must be valid, even if no question is pending.
        $predSource = $v['predecessor_source'] ?? null;
        if ($predSource !== null && !Validator::deviceSource($predSource)) {
            return $bad('Invalid predecessor ID (64 lowercase hex characters)', 'predecessor_source');
        }
        $predAnswer = $v['predecessor_answer'] ?? null;
        if ($predAnswer !== null && !in_array($predAnswer, self::PREDECESSOR_ANSWERS, true)) {
            return $bad('Invalid predecessor answer (same, new or later)', 'predecessor_answer');
        }
        try {
            $paired = $this->pairing->redeem(
                $req['code'], $req['device_name'], $req['os'], $req['arch'], $req['device_source'], ($this->clock)(), $explicit,
                $signKey, $previousRaw, $req['plugin_version'], $predSource, $predAnswer,
            );
        } catch (BadCodeException $e) {
            $this->audit->request($r, 'pairing_failed', null);
            return Response::error(401, $e->getMessage());
        } catch (SourceTaken $e) {
            $this->audit->request($r, 'pairing_rejected', $e->userId);
            return Response::error(409, $e->getMessage());
        } catch (PredecessorQuestion $e) {
            // Only information and a recommendation; the plugin formulates the question text and the consequences. Code and proof stay valid.
            $this->audit->request($r, 'pairing_predecessor_asked', $e->userId, ['device' => $e->predecessor['device_id']]);
            return Response::json(409, ['error' => 'predecessor_question', 'predecessor' => $e->predecessor, 'recommended' => $e->recommended]);
        } catch (ProofReused $e) {
            // A proof is valid only once (decision Z9 a); the code stays valid.
            $this->audit->request($r, 'pairing_rejected', $e->userId);
            return $bad($e->getMessage(), 'sign_public_key_proof');
        }
        $this->audit->request($r, $paired['repaired'] ? 'device_paired_again' : 'device_paired', $paired['user_id'], ['device' => $paired['device_id']]);
        return Response::json(200, [
            'device_id' => $paired['device_id'],
            'device_key' => $paired['key'],
            // Empty without a stored certificate: the plugin then checks like a browser.
            'ca_fingerprint' => $this->settings->caFingerprint(),
            'repaired' => $paired['repaired'],
            // Canonical Base64 (Validator::signKey), so exactly as sent.
            'sign_keys_refused' => array_map('base64_encode', $paired['sign_keys_refused']),
        ]);
    }

    /**
     * The public CA certificate. Only the newly encoded first CERTIFICATE block is output
     * (see ServerSettings), never raw text; 404 without a stored certificate.
     *
     * @param array<string,string> $params
     */
    private function ca(Request $r, array $params): Response
    {
        $pem = $this->settings->caPem();
        if ($pem === null) {
            return Response::error(404, 'Not found');
        }
        return (new Response(200, $pem))->withHeader('Content-Type', 'application/x-pem-file');
    }
}
