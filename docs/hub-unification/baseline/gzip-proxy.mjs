/**
 * Phase 9 speed tests: a local stand-in for the live server (public/.htaccess). The local servers
 * (php -S, artisan serve) neither compress nor send cache headers, which hides what a slow link costs.
 * This forwards to a local app, gzips text responses (mod_deflate) and, with IMMUTABLE=1, gives
 * /build/assets/* the year-long cache header the hub's .htaccess sets. Use it in front of both apps.
 *
 *   node gzip-proxy.mjs <listen port> <app port>        e.g. 8120 8020 (hc-hr)
 *   IMMUTABLE=1 node gzip-proxy.mjs 8103 8003            (the hub, debug off)
 */
import http from 'node:http';
import zlib from 'node:zlib';
const [listen, target] = process.argv.slice(2).map(Number);
const textual = /text\/|javascript|json|svg|xml/;
http.createServer((req, res) => {
    const upstream = http.request({ host: '127.0.0.1', port: target, path: req.url, method: req.method, headers: req.headers }, (up) => {
        const headers = { ...up.headers };
        const gzip = textual.test(headers['content-type'] ?? '') && /gzip/.test(req.headers['accept-encoding'] ?? '') && !headers['content-encoding'];
        if (gzip) {
            delete headers['content-length'];
            headers['content-encoding'] = 'gzip';
            headers['vary'] = 'Accept-Encoding';
        }
        if (process.env.IMMUTABLE && req.url.startsWith('/build/assets/') && up.statusCode === 200) {
            headers['cache-control'] = 'public, max-age=31536000, immutable'; // as public/.htaccess
        }
        res.writeHead(up.statusCode, headers);
        (gzip ? up.pipe(zlib.createGzip({ level: 6 })) : up).pipe(res);
    });
    upstream.on('error', () => { res.writeHead(502); res.end(); });
    req.pipe(upstream);
}).listen(listen, '127.0.0.1', () => console.log(`gzip proxy ${listen} -> ${target}`));
