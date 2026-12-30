<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Has to run before the session starts, which would keep a refused address and open it later on.
 */
class VerifyLinkOrigin
{
    /**
     * Links (GET) that change something. They carry no token like forms do, so they
     * only work from the app's own pages.
     *
     * @var array<int, string>
     */
    protected $links = [
        '*.cancelled',
        '*.disable',
        '*.duplicate',
        '*.email',
        '*.enable',
        '*.end',
        '*.invite',
        '*.received',
        '*.restored',
        '*.sent',
        '*.uninstall',
        'companies.export',
        'updates.run', // its page starts the update by itself
    ];

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (! $request->routeIs(...$this->links) || $this->isFromOwnPage($request)) {
            return $next($request);
        }

        return response()->view('errors.403', ['message' => trans('errors.message.link')], 403);
    }

    protected function isFromOwnPage(Request $request): bool
    {
        $site = $request->header('Sec-Fetch-Site');
        $referer = $request->header('Referer');

        if ($referer && Str::betweenFirst($referer, '://', '/') !== $request->getHttpHost()) {
            return false;
        }

        // The page that refuses a link has the link's own address, and whatever it loads may be redirected back to it
        if ($referer && rtrim(Str::before(Str::after($referer, '://'), '?'), '/') === Str::after($request->url(), '://')) {
            return false;
        }

        // Nobody clicks on a picture's or a script's address
        if (! in_array($request->header('Sec-Fetch-Dest', 'document'), ['document', 'empty'])) {
            return false;
        }

        // Browsers send Sec-Fetch-Site only over https, and any page can hold back the Referer, so one of them is needed
        return $site ? $site === 'same-origin' : (bool) $referer;
    }
}
