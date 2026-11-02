<?php
declare(strict_types=1);

namespace Kip\Cms\Admin\Controllers;

use Kip\Cms\Admin\Gate;
use Kip\Cms\Admin\Screen;
use Kip\Cms\Admin\SettingsForm;
use Kip\Cms\CachePurger;
use Kip\Cms\Settings;
use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Delete;
use Kip\Routing\Get;
use Kip\Routing\Post;
use Kip\Routing\Put;

/**
 * Edits content/settings.json. Settings feed canonical URLs, JSON-LD, the sitemap and the feed
 * and are not table-backed, so a save clears the whole page cache.
 */
final class SettingsController
{
    public function __construct(
        private readonly Gate $gate,
        private readonly Screen $screen,
        private readonly Request $request,
        private readonly Settings $settings,
        private readonly CachePurger $purger,
        private readonly \PDO $pdo,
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
        $all = $this->settings->all();
        $same = is_array($all['same_as'] ?? null) ? implode("\n", array_map('strval', array_filter($all['same_as'], 'is_scalar'))) : '';
        return $this->form([], [
            'name' => $this->settings->name(),
            'description' => $this->settings->description(),
            'base_url' => $this->settings->baseUrl(),
            'org_type' => $this->settings->orgType(),
            'org_name' => is_string($all['org_name'] ?? null) ? $all['org_name'] : '',
            'timezone' => $this->settings->timezone(),
            'logo' => is_string($all['logo'] ?? null) ? $all['logo'] : '',
            'same_as' => $same,
            'analytics' => $this->settings->analytics() ? '1' : '0',
        ], $this->request->str('done') === 'saved' ? 'Settings saved. The page cache was cleared.' : '');
    }

    #[Get]
    #[Post]
    #[Put]
    #[Delete]
    public function save(): Response
    {
        if ($deny = $this->gate->guard('POST')) {
            return $deny;
        }
        $in = [];
        foreach (SettingsForm::FIELDS as $field) {
            $in[$field] = $this->request->postStr($field);
        }
        $errors = [];
        // The read and the write share one lock, so a second admin's save is never overwritten.
        $this->settings->update(static function (array $current) use ($in, &$errors): ?array {
            [$next, $errors] = SettingsForm::apply($current, $in);
            return $errors === [] ? $next : null;
        });
        if ($errors !== []) {
            return $this->form($errors, array_map('trim', $in), '', 422);
        }
        // Stores the new file hash too, so the next Tick does not purge a second time.
        $this->purger->syncSettings($this->pdo, $this->settings);
        return $this->gate->changed(Response::redirect('/admin/cms/settings?done=saved'));
    }

    /**
     * @param list<string> $errors
     * @param array<string, string> $in
     */
    private function form(array $errors, array $in, string $notice, int $status = 200): Response
    {
        return $this->screen->render('settings', 'Settings', [
            'nav' => 'settings',
            'errors' => $errors,
            'in' => $in,
            'notice' => $notice,
            'zones' => \DateTimeZone::listIdentifiers(),
            'hostSet' => $this->settings->overridden(),
        ], $status);
    }
}
