<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * "Was this article helpful?" votes: one per person per article,
 * changeable but never stackable.
 */
final class ArticleVotes
{
    /**
     * Record a vote and recount the article's totals. Returns a message for the toast.
     */
    public static function record(BaseConnection $db, int $articleId, int $userId, string $vote): string
    {
        $vote    = $vote === 'up' ? 'up' : 'down';
        $article = $db->table('articles')->where('id', $articleId)->get()->getRowArray();
        if (! $article) {
            return lang('Common.vote.gone');
        }

        $existing = $db->table('article_votes')
            ->where('article_id', $articleId)->where('user_id', $userId)->get()->getRowArray();

        if ($existing && $existing['vote'] === $vote) {
            $msg = lang('Common.vote.already');
        } elseif ($existing) {
            $db->table('article_votes')->where('id', $existing['id'])->update(['vote' => $vote, 'created_at' => date('Y-m-d H:i:s')]);
            $msg = lang('Common.vote.changed');
        } else {
            $db->table('article_votes')->insert([
                'article_id' => $articleId, 'user_id' => $userId,
                'vote'       => $vote, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $msg = lang($vote === 'up' ? 'Common.vote.up' : 'Common.vote.down');
        }

        // Totals are always derived from the votes table, never incremented blindly.
        $up   = $db->table('article_votes')->where('article_id', $articleId)->where('vote', 'up')->countAllResults();
        $down = $db->table('article_votes')->where('article_id', $articleId)->where('vote', 'down')->countAllResults();
        $db->table('articles')->where('id', $articleId)->update(['up_votes' => $up, 'down_votes' => $down]);

        return $msg;
    }
}
