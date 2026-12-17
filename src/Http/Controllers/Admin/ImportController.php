<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AuthService;
use App\Services\ImportService;

/** Upload an IEBC file, read the validation report, then import or discard it. */
final class ImportController extends AdminController
{
    public function __construct(View $view, Config $config, Session $session, private readonly ImportService $imports)
    {
        parent::__construct($view, $config, $session);
    }

    public function index(Request $req): Response
    {
        $page = max(1, (int) $req->query('page', 1));
        $res = $this->imports->recent($page, 25);
        return $this->render('admin/imports/index.html.twig', [
            'section' => 'imports', 'upload_limit' => ImportService::uploadLimit(), 'rows' => $res['rows'], 'total' => $res['total'], 'page' => $page, 'pages' => max(1, (int) ceil($res['total'] / 25)),
        ]);
    }

    public function upload(Request $req): Response
    {
        $f = $req->files['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            $msg = match ($f['error'] ?? UPLOAD_ERR_NO_FILE) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => self::tooBig(),
                UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
                default => 'The upload did not complete. Try again.',
            };
            return $this->redirect('imports', null, $msg);
        }
        $asAt = $this->str($req, 'as_at', 10);
        $expected = preg_replace('/\D/', '', $this->str($req, 'expected_total', 12));
        try {
            $b = $this->imports->preview((string) $f['tmp_name'], (string) $f['name'], $this->adminId($req), $asAt !== '' ? $asAt : null,
                $expected !== '' ? (int) $expected : null);
        } catch (\DomainException $e) {
            return $this->redirect('imports', null, $e->getMessage());
        }
        return $this->redirect('imports/' . $b['id'], $b['error_count'] > 0 ? null : 'File checked. Read the report, then import it.',
            $b['error_count'] > 0 ? 'The file has errors and cannot be imported. See the report below.' : null);
    }

    public static function tooBig(): string
    {
        return sprintf('The file is larger than this server accepts (%s MB). Upload IEBC\'s CSV or text version of the list, '
            . 'or ask your host to raise upload_max_filesize and post_max_size.', number_format(ImportService::uploadLimit() / 1048576, 1));
    }

    public function show(Request $req): Response
    {
        $b = $this->imports->batch((int) $req->param('id')) ?? throw HttpException::notFound('Import not found.');
        return $this->render('admin/imports/show.html.twig', ['section' => 'imports', 'b' => $b]);
    }

    public function confirm(Request $req): Response
    {
        $id = (int) $req->param('id');
        $admin = $req->attributes['admin'];
        $replace = (bool) $req->input('replace');
        $accept = (bool) $req->input('accept_differences');
        if ($replace && !AuthService::can($admin, 'imports.replace')) {
            return $this->redirect("imports/$id", null, 'You do not have permission to replace a file that is already loaded.');
        }
        if ($accept && !AuthService::can($admin, 'imports.accept_differences')) {
            return $this->redirect("imports/$id", null, 'You do not have permission to accept differences between source files.');
        }
        try {
            $b = $this->imports->confirm($id, $this->adminId($req), $replace, $accept);
        } catch (\DomainException $e) {
            return $this->redirect("imports/$id", null, $e->getMessage());
        }
        $msg = match ($b['status']) {
            'imported' => 'Imported. The snapshot was rebuilt; check it before publishing.',
            'imported_with_differences' => 'Imported with recorded differences. Check the snapshot before publishing.',
            'conflict' => null,
            'unchanged' => 'This file was already loaded, so nothing changed.',
            default => null,
        };
        return $this->redirect("imports/$id", $msg, $msg === null ? 'The file was not imported. See the outcome below.' : null);
    }

    public function discard(Request $req): Response
    {
        $id = (int) $req->param('id');
        try {
            $this->imports->discard($id, $this->adminId($req));
        } catch (\DomainException $e) {
            return $this->redirect("imports/$id", null, $e->getMessage());
        }
        return $this->redirect('imports', 'The upload was discarded.');
    }
}
