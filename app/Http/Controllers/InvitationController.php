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
        $slug = $this->guestSlug($request);
        $guestName = $this->guestName($slug);
        $personalizedTitle = $guestName === '' ? null : 'Undangan untuk '.$guestName;
        $metadata = view('undangan.share-metadata', [
            'pageTitle' => $personalizedTitle ?? 'The Next Market Opportunity: ARE YOU READY?',
            'title' => $personalizedTitle ?? 'Undangan The Next Market Opportunity',
            'previewUrl' => route('undangan', $personalizedTitle === null ? [] : ['to' => $slug]),
        ])->render();
        $page = File::get(resource_path('views/undangan/the_next_market_opportunity.html'));
        $pageWithMetadata = preg_replace_callback('~<title>[^<]*</title>~', static fn (): string => $metadata, $page, 1);

        return response($pageWithMetadata ?? $page)
            ->header('Cache-Control', 'private, no-store');
    }

    private function guestSlug(Request $request): string
    {
        // Read the original query so the invitation's leading-space convention survives TrimStrings.
        parse_str((string) $request->server('QUERY_STRING', ''), $query);

        foreach (['to', 'tamu', 'guest'] as $parameter) {
            $slug = $query[$parameter] ?? null;
            if (is_string($slug) && $slug !== '') {
                return $slug;
            }
        }

        return '';
    }

    private function guestName(string $slug): string
    {
        $name = trim(preg_replace('/[\s_-]+/u', ' ', $slug) ?? '');
        if (! str_starts_with($slug, ' ')) {
            $name = preg_replace('/^(?:bapak|pak|bpk|ibu)\.?(?: |$)/i', '', $name) ?? '';
        }

        return Str::title($name);
    }
}
