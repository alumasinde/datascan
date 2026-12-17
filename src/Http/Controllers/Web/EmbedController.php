<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Core\Request;
use App\Core\Response;

/** Small chart cards other sites can put in an iframe. Framing is allowed only under /embed/. */
final class EmbedController extends WebController
{
    public function area(Request $req): Response
    {
        $rs = $this->requireSnapshot($req);
        $level = (string) $req->param('level');
        if ($level === 'national') {
            $p = $this->stats->overview($rs);
        } else {
            $p = $this->stats->profile($rs, $level, $this->stats->area($level, (string) $req->param('code')));
            unset($p['children']);
        }
        $res = $this->render($req, 'embed/area.html.twig', ['rs' => $rs, 'p' => $p, 'level' => $level, 'robots' => 'noindex, follow']);
        return $res;
    }
}
