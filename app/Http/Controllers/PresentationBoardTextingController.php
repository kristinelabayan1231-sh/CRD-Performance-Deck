<?php

namespace App\Http\Controllers;

use App\Services\PresentationBoardTexting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The customers, replies and chats behind the Presentation Board's texting and AI figures, fetched on the first click so
 * the board itself stays small.
 */
class PresentationBoardTextingController extends Controller
{
    public function __invoke(Request $request, PresentationBoardTexting $texting): Response
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $details = $texting->details($month);

        abort_if($details === null, 404);

        return response($details, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }
}
