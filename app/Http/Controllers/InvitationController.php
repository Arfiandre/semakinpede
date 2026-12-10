<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class InvitationController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $guestName = $this->guestName($request);
        $metadata = view('undangan.share-metadata', [
            'title' => $guestName === ''
                ? 'Undangan The Next Market Opportunity'
                : 'Undangan untuk '.$guestName,
        ])->render();
        $page = File::get(resource_path('views/undangan/the_next_market_opportunity.html'));

        return response(Str::replaceFirst('</title>', "</title>\n".$metadata, $page))
            ->header('Cache-Control', 'private, no-store');
    }

    private function guestName(Request $request): string
    {
        // Read the original query so the invitation's leading-space convention survives TrimStrings.
        parse_str((string) $request->server('QUERY_STRING', ''), $query);

        foreach (['to', 'tamu', 'guest'] as $parameter) {
            $slug = $query[$parameter] ?? null;
            if (! is_string($slug) || $slug === '') {
                continue;
            }

            $name = trim(preg_replace('/[\s_-]+/u', ' ', $slug) ?? '');
            if (! str_starts_with($slug, ' ')) {
                $name = preg_replace('/^(?:bapak|pak|bpk|ibu)\.?(?: |$)/i', '', $name) ?? '';
            }

            return Str::title($name);
        }

        return '';
    }
}
