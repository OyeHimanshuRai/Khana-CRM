<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Takes the browser's "this would have been blocked" reports (App\Support\Csp, report mode).
 *
 * Anybody can post here, so it trusts nothing: the body is size-limited, only a few fields are kept, each cut short,
 * the page address is reduced to its path (a query string can carry a token), and browser-extension noise is dropped.
 * It always answers 204, so it tells a caller nothing.
 */
class CspReportController extends Controller
{
    private const MAX_BYTES = 8192;

    /** Things a visitor's own browser adds that are not this site's doing. */
    private const NOISE = ['chrome-extension:', 'moz-extension:', 'safari-extension:', 'safari-web-extension:', 'webkit-masked-url:'];

    public function __invoke(Request $request): Response
    {
        $raw = substr((string) $request->getContent(), 0, self::MAX_BYTES);
        $data = json_decode($raw, true);

        if (! is_array($data)) {
            return response()->noContent();
        }

        // The old format is {"csp-report": {...}}; the newer one is a list of {"type": "csp-violation", "body": {...}}.
        $reports = isset($data['csp-report']) ? [$data['csp-report']] : array_map(fn ($r) => is_array($r) ? ($r['body'] ?? $r) : [], array_slice(array_values($data), 0, 5));

        foreach ($reports as $report) {
            if (! is_array($report)) {
                continue;
            }

            $blocked = (string) ($report['blocked-uri'] ?? $report['blockedURL'] ?? $report['blockedURI'] ?? '');
            $source = (string) ($report['source-file'] ?? $report['sourceFile'] ?? '');

            foreach (self::NOISE as $prefix) {
                if (str_starts_with($blocked, $prefix) || str_starts_with($source, $prefix)) {
                    continue 2;
                }
            }

            Log::channel('csp')->info('csp', [
                'directive' => $this->cut($report['violated-directive'] ?? $report['effectiveDirective'] ?? $report['effective-directive'] ?? '', 60),
                'blocked' => $this->cut($this->withoutQuery($blocked), 160),
                'page' => $this->cut($this->path((string) ($report['document-uri'] ?? $report['documentURL'] ?? '')), 120),
                'source' => $this->cut($this->withoutQuery($source), 120),
                'line' => (int) ($report['line-number'] ?? $report['lineNumber'] ?? 0),
                'sample' => $this->cut($report['script-sample'] ?? $report['sample'] ?? '', 80),
                'disposition' => $this->cut($report['disposition'] ?? '', 10),
            ]);
        }

        return response()->noContent();
    }

    private function cut(mixed $value, int $max): string
    {
        return mb_substr(preg_replace('/[\r\n\t]+/', ' ', (string) $value) ?? '', 0, $max);
    }

    private function path(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_PATH) ?: '');
    }

    private function withoutQuery(string $url): string
    {
        return strtok($url, '?#') ?: '';
    }
}
