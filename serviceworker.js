// Don't handle "fetch" here: Firefox then reports links on other websites as our own, and
// App\Http\Middleware\VerifyLinkOrigin lets them through. Older workers did, so replace them at once.
self.addEventListener("install", () => self.skipWaiting());
