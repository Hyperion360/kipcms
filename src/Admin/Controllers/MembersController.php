<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Csv;
use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Screen;
use Kip\Database;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/** Email captures: a list and a CSV download. The table is persistent, so a rebuild never clears it. */
final class MembersController
{
    private const SHOWN = 200;

    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Database $db,
    ) {
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function index(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        return $this->screen->render('members', 'Members', [
            'nav' => 'members',
            'rows' => $this->db->all('SELECT email, source, created_at FROM members ORDER BY created_at DESC, email LIMIT ' . self::SHOWN),
            'total' => (int) ($this->db->one('SELECT COUNT(*) AS n FROM members')['n'] ?? 0),
            'shown' => self::SHOWN,
        ]);
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function export(): Response
    {
        if ($deny = $this->gate->guard()) {
            return $deny;
        }
        $csv = Csv::row(['email', 'source', 'created_at']);
        foreach ($this->db->all('SELECT email, source, created_at FROM members ORDER BY created_at, email') as $r) {
            $csv .= Csv::row([(string) $r['email'], (string) $r['source'], (string) $r['created_at']]);
        }
        return (new Response($csv, 200))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="members.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
