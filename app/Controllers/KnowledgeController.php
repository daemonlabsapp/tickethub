<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Enums\Role;
use App\Libraries\Audit;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

class KnowledgeController extends BaseController
{
    public function index(): string
    {
        $q        = trim((string) $this->request->getGet('q'));
        $all      = $this->db->table('articles')->orderBy('updated_at', 'DESC')->get()->getResultArray();
        $articles = $all;
        if ($q !== '') {
            // Search narrows the list; the category rail keeps counting the full set.
            $b = $this->db->table('articles')->orderBy('updated_at', 'DESC')
                ->groupStart()->like('title', th_like($q))->orLike('body', th_like($q))->orLike('tags', th_like($q))->groupEnd();
            $articles = $b->get()->getResultArray();
        }

        return view('agent/kb', $this->agentShared() + [
            'title'    => lang('Kb.list.title'), 'nav' => 'kb',
            'articles' => $articles, 'allArticles' => $all, 'q' => $q,
            'cat'      => (string) ($this->request->getGet('cat') ?: 'All'),
            'users'    => $this->users(),
        ]);
    }

    /**
     * "vpn, remote access" → ["vpn", "remote access"], de-duplicated, capped.
     */
    private static function parseTags(?string $raw): array
    {
        $tags = [];

        foreach (preg_split('/[,\n]+/', (string) $raw) ?: [] as $t) {
            $t = mb_strtolower(trim($t));
            if ($t !== '' && mb_strlen($t) <= 30 && ! in_array($t, $tags, true)) {
                $tags[] = $t;
            }
        }

        return array_slice($tags, 0, 12);
    }

    public function article(int $id): RedirectResponse|string
    {
        $a = $this->db->table('articles')->where('id', $id)->get()->getRowArray();
        if (! $a) {
            $this->toast(lang('Kb.toast.notFound'), 'warn');

            return redirect()->to('/app/kb');
        }
        $this->db->table('articles')->where('id', $id)->update(['views' => (int) $a['views'] + 1]);
        $related = $this->db->table('articles')->where('category', $a['category'])->where('id !=', $id)->limit(3)->get()->getResultArray();

        return view('agent/article', $this->agentShared() + [
            'title' => $a['title'], 'nav' => 'kb',
            'a'     => $a, 'related' => $related, 'users' => $this->users(),
        ]);
    }

    public function vote(int $id): RedirectResponse
    {
        $this->toast($this->recordVote($id, (string) $this->request->getPost('vote')));

        return redirect()->back();
    }

    public function update(int $id): RedirectResponse
    {
        $a = $this->db->table('articles')->where('id', $id)->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $a || empty($p['title']) || empty($p['body'])) {
            $this->toast(lang('Kb.toast.needBoth'), 'warn');

            return redirect()->back();
        }
        $this->db->table('articles')->where('id', $id)->update([
            'title'      => $p['title'], 'category' => ($p['category'] ?? '') ?: $a['category'],
            'status'     => ($p['status'] ?? '') === 'Published' ? 'Published' : 'Draft',
            'body'       => th_sanitize_html($p['body']),
            'tags'       => json_encode(self::parseTags($p['tags'] ?? null)),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->toast(lang('Kb.toast.saved'));

        return redirect()->to('/app/kb/' . $id);
    }

    public function delete(int $id): RedirectResponse
    {
        // Catalog items and articles are shared service-desk content: one agent
        // deleting them affects every requester. Gate it the way changes and
        // announcements already are.
        if (! Role::isManager($this->me['role'] ?? '')) {
            $this->toast(lang('Kb.toast.deleteForbidden'), 'warn');

            return redirect()->to('/app/kb');
        }
        $a = $this->db->table('articles')->where('id', $id)->get()->getRowArray();
        if ($a) {
            // Votes go with the article and a problem that pointed at it as its
            // known-error write-up no longer does (the foreign keys do the same;
            // doing it here keeps it right on a database not yet migrated).
            $this->db->transStart();
            $this->db->table('article_votes')->where('article_id', $id)->delete();
            $this->db->table('problems')->where('kb_article_id', $id)->update(['kb_article_id' => null]);
            $this->db->table('articles')->where('id', $id)->delete();
            if ($this->db->transComplete()) {
                Audit::log('article.deleted', $a['title']);
                $this->toast(lang('Kb.toast.deleted'), 'bad');
            }
        }

        return redirect()->to('/app/kb');
    }

    /**
     * Articles that might answer a request before it becomes a ticket.
     */
    public function suggest(): ResponseInterface|string
    {
        return $this->kbSuggestions((string) $this->request->getGet('q'), 'app/kb/');
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['title']) || empty($p['body'])) {
            $this->toast(lang('Kb.toast.giveBoth'), 'warn');

            return redirect()->back();
        }
        $now = date('Y-m-d H:i:s');
        // Plain text typed into the create form is wrapped into paragraphs; anything
        // that already looks like HTML is kept (and sanitised) so both forms agree.
        $body  = trim($p['body']);
        $paras = preg_match('/<(p|h2|ul|ol|div)\b/i', $body)
            ? th_sanitize_html($body)
            : '<p>' . str_replace("\n", '</p><p>', esc($body)) . '</p>';
        $this->db->table('articles')->insert([
            'title'      => $p['title'], 'category' => ($p['category'] ?? '') ?: 'Accounts & access',
            'status'     => ($p['status'] ?? '') === 'Published' ? 'Published' : 'Draft',
            'author_id'  => $this->me['id'], 'body' => $paras, 'tags' => json_encode(self::parseTags($p['tags'] ?? null)),
            'views'      => 0, 'up_votes' => 0, 'down_votes' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->toast(lang('Kb.toast.saved'));

        return redirect()->to('/app/kb');
    }
}
