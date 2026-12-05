<?php
/**
 * API passthrough: Apache -> PHP -> Node on 127.0.0.1:5050.
 *
 * WHY THIS EXISTS
 * ---------------
 * This used to be one line of .htaccess:
 *
 *   RewriteRule ^api/(.*)$ http://127.0.0.1:5050/api/$1 [P,QSA,L]
 *
 * In December 2026 that began returning 403 for every API request while the
 * static pages carried on serving normally. The Node process was healthy and
 * answering on 127.0.0.1:5050 the whole time, and the rule was still present
 * and still matching — `/api` gave 404 (no match) while `/api/` gave 403
 * (matched, then refused). A test rule proxying to port 80, which is
 * certainly allowed, returned 403 as well, so it was not the port and not
 * the app: mod_proxy is simply no longer available to .htaccess on this
 * shared host.
 *
 * There is no "Setup Node.js App" on this plan either, so Passenger is not an
 * option. PHP is available and can reach 127.0.0.1:5050, so it carries the
 * request instead. This is a workaround for a host limitation, not a design
 * anyone would choose: it costs a PHP process per API call. If the API ever
 * moves to a host of its own, delete this file and the rewrite that points
 * at it.
 *
 * WHAT IT HAS TO GET RIGHT
 * ------------------------
 * Everything mod_proxy did silently, which is easy to under-do:
 *   - the method, path and query string, unchanged
 *   - the request headers, above all Authorization and Cookie: without them
 *     every signed-in request looks anonymous and the site appears to work
 *     while quietly logging everyone out
 *   - the raw body, unparsed, so JSON arrives byte for byte
 *   - the response status, and Set-Cookie *in full* (there are several, and
 *     the refresh token is one of them)
 *   - the body as bytes, because this also carries image renditions
 */

declare(strict_types=1);

const UPSTREAM = 'http://127.0.0.1:5050';
const TIMEOUT  = 30;

/* The original URI, not the rewritten one. Apache leaves REQUEST_URI as the
   browser sent it, which already carries the /api prefix and the query
   string, so nothing has to be reassembled from parts and no query parameter
   can be lost on the way. */
$uri = $_SERVER['REQUEST_URI'] ?? '/';

/* Refuse anything that is not under /api/. The rewrite should make this
   impossible; it is here so that a mistake in the rewrite cannot turn this
   file into an open forwarder to the loopback interface. */
if (strpos($uri, '/api/') !== 0) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"success":false,"message":"Not found"}';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body   = file_get_contents('php://input');

/* Forward the request headers.

   Host is dropped: the upstream is addressed by IP and should see its own.
   Content-Length and Transfer-Encoding are dropped because curl recalculates
   them, and a stale value truncates the body. Connection is hop-by-hop. */
$skip = ['host' => 1, 'content-length' => 1, 'transfer-encoding' => 1, 'connection' => 1];
$headers = [];
foreach ($_SERVER as $key => $value) {
    if (strpos($key, 'HTTP_') !== 0) continue;
    $name = strtolower(str_replace('_', '-', substr($key, 5)));
    if (isset($skip[$name])) continue;
    $headers[] = $name . ': ' . $value;
}
/* Content-Type does not appear as HTTP_* in every SAPI. */
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $headers[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
}

/* The app runs with TRUST_PROXY=1 and reads these to decide the client's
   address for rate limiting and to build absolute URLs. Set here rather than
   passed through, so a client cannot spoof its own address by sending the
   header itself — the value is overwritten with what Apache observed. */
$headers[] = 'X-Forwarded-For: ' . ($_SERVER['REMOTE_ADDR'] ?? '');
$headers[] = 'X-Forwarded-Proto: ' . (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http' : 'https');
$headers[] = 'X-Forwarded-Host: ' . ($_SERVER['HTTP_HOST'] ?? '');

$ch = curl_init(UPSTREAM . $uri);
curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => TIMEOUT,
    CURLOPT_CONNECTTIMEOUT => 5,
    /* The API answers 301 for an image that lives elsewhere and 302 on an
       OAuth hand-off. Those belong to the browser, so they are passed back
       rather than followed here. */
    CURLOPT_FOLLOWLOCATION => false,
    /* Binary safe: image renditions come through this path too. */
    CURLOPT_BINARYTRANSFER => true,
]);

if ($body !== '' && $body !== false) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
}

/* Collect the upstream response headers and re-emit them, because the ones
   that matter here are not reconstructible: Set-Cookie (several, including
   the refresh token), ETag and Cache-Control for image caching, and Location
   for the OAuth redirect. */
$passthrough = [];
curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$passthrough) {
    $len = strlen($line);
    $trimmed = trim($line);
    if ($trimmed === '' || stripos($trimmed, 'HTTP/') === 0) return $len;

    $colon = strpos($trimmed, ':');
    if ($colon === false) return $len;

    $name = strtolower(substr($trimmed, 0, $colon));
    /* Hop-by-hop, or recalculated by PHP on the way out. Re-sending the
       upstream's Content-Length after PHP has buffered the body is how a
       response gets truncated. */
    if (in_array($name, ['transfer-encoding', 'connection', 'content-length', 'keep-alive'], true)) {
        return $len;
    }
    $passthrough[] = $trimmed;
    return $len;
});

$response = curl_exec($ch);
$status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error    = curl_error($ch);
curl_close($ch);

if ($response === false || $status === 0) {
    /* The app is down or wedged. 502 is the honest answer and is what the
       keepalive watchdog and anyone reading the logs expect to see. */
    http_response_code(502);
    header('Content-Type: application/json');
    error_log('API passthrough could not reach ' . UPSTREAM . ': ' . $error);
    echo '{"success":false,"message":"The API is not responding. Please try again."}';
    exit;
}

http_response_code($status);
foreach ($passthrough as $header) {
    /* false: add, never replace. Several Set-Cookie headers must all survive;
       replacing would leave only the last one and silently break sessions. */
    header($header, false);
}

/* 204 and 304 carry no body by definition, and sending one makes the
   response invalid. */
if ($status !== 204 && $status !== 304) {
    echo $response;
}
