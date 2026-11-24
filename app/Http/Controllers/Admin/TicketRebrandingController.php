<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;

/**
 * Ticket Rebranding module.
 *
 * The module is a self-contained, browser-only app (pdf.js + pdf-lib) kept unmodified in
 * resources/modules/ticket-rebranding. It is shown inside the normal admin layout in an iframe,
 * and its files are served through this controller (behind the `auth` middleware) so that the
 * tool is only reachable for logged-in users. Tickets are processed in the browser and are
 * never uploaded to the server.
 *
 * To update the module, replace index.html and assets/ in resources/modules/ticket-rebranding.
 */
class TicketRebrandingController extends Controller
{
    /** File types the module ships with. Anything else is refused. */
    private const MIME_TYPES = [
        'html'  => 'text/html; charset=UTF-8',
        'js'    => 'text/javascript; charset=UTF-8',
        'css'   => 'text/css; charset=UTF-8',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'svg'   => 'image/svg+xml',
        'woff2' => 'font/woff2',
        'txt'   => 'text/plain; charset=UTF-8',
    ];

    public function index()
    {
        return view('admin.ticket_rebranding.index');
    }

    /**
     * Serve index.html or a file under assets/ of the module.
     */
    public function file(?string $path = null)
    {
        // The module uses relative asset URLs, so it must always be opened as …/app/index.html.
        if ($path === null || $path === '') {
            return redirect()->route('ticket_rebranding.file', 'index.html');
        }

        $base = realpath(resource_path('modules/ticket-rebranding'));
        $file = $base ? realpath($base . DIRECTORY_SEPARATOR . $path) : false;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $allowed = $file
            && is_file($file)
            && strpos($file, $base . DIRECTORY_SEPARATOR) === 0
            && ($path === 'index.html' || strpos($path, 'assets/') === 0)
            && isset(self::MIME_TYPES[$extension]);

        abort_unless($allowed, 404);

        $response = response()->file($file, [
            'Content-Type'           => self::MIME_TYPES[$extension],
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'SAMEORIGIN',
            'Referrer-Policy'        => 'no-referrer',
        ]);

        // File responses default to "public"; keep them private so no shared cache/CDN serves them without login.
        // Assets are versioned with ?v=… in index.html, so the browser may cache them; the page itself is revalidated.
        $response->headers->set('Cache-Control', $extension === 'html' ? 'private, no-cache' : 'private, max-age=2592000');

        return $response;
    }
}
