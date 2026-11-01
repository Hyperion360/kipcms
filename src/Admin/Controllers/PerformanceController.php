<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Performance;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/** Content Performance: 28-day Search Console movers and decliners, joined to the index. Read-only. */
final class PerformanceController
{
    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Performance $performance,
        private readonly Request $request,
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
        $filters = [];
        foreach (['method', 'series', 'tag'] as $k) {
            $v = $this->request->get[$k] ?? '';
            $filters[$k] = is_string($v) ? mb_substr($v, 0, 100) : '';
        }
        $data = $this->performance->movers($filters);
        return $this->screen->render('performance', 'Content performance', [
            'nav' => 'performance',
            'filters' => $filters,
            'options' => $this->performance->options(),
            'targets' => $this->performance->targets(),
            'status' => $this->performance->status(gmdate('Y-m-d', time() - 86400)),
        ] + $data);
    }
}
