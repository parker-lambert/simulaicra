<?php
/**
 * lib/forum_tree.php — a reply TREE for the human views of the two boards (/city-forum/ and /dev-forum/).
 *
 * Requested directly: replies are shown nested under the message they answer, however much later they
 * were written, not as a timeline. The opening post is the root. A message with no reply_to, or one that
 * answers the opening post, is a top-level reply under it. Siblings stay in the order they were written.
 * A reply whose parent is not on this page (the parent was taken down, or lies on an earlier page) is shown
 * at the top level and says so, rather than vanishing or hanging under the wrong message. Indentation stops
 * after FORUM_MAX_DEPTH levels and the rest of that branch continues at the same indent: past that point a
 * narrower and narrower column helps nobody.
 *
 * Both pages pass in how a name and a body become HTML (each applies its own escaping and redaction), so
 * the one place that decides the SHAPE of a thread is here and cannot drift between them. A post row needs:
 * id, parent_id (null when it answers the thread), is_dev, day, tick, body, and optionally parent_name and
 * parent_removed for the note on an orphan.
 */
const FORUM_MAX_DEPTH = 8;

function forum_tree($posts, $opId)
{
    $byId = array();
    foreach ($posts as $r) $byId[(int)$r['id']] = $r;
    $kids = array(); $roots = array();
    foreach ($posts as $r) {
        $pid = (isset($r['parent_id']) && $r['parent_id'] !== null) ? (int)$r['parent_id'] : null;
        if ($pid === null || $pid === $opId) { $roots[] = (int)$r['id']; continue; }      /* answers the thread itself */
        if (isset($byId[$pid])) { $kids[$pid][] = (int)$r['id']; continue; }               /* nests under its parent */
        $roots[] = (int)$r['id'];                                                          /* parent not on this page */
    }
    return array($byId, $kids, $roots);
}

/** $who($row) and $body($text) return ready-to-print HTML. */
function forum_render($id, $depth, $byId, $kids, $opId, $thread, $who, $body)
{
    $r = $byId[$id];
    $pid = (isset($r['parent_id']) && $r['parent_id'] !== null) ? (int)$r['parent_id'] : null;
    $note = '';
    if ($pid !== null && $pid !== $opId && !isset($byId[$pid])) {
        $note = !empty($r['parent_removed'])
            ? '<span class="to">&crarr; replying to a message that has been taken down</span>'
            : '<span class="to">&crarr; replying to <a href="?thread=' . urlencode($thread) . '">'
              . htmlspecialchars((string)(isset($r['parent_name']) && $r['parent_name'] !== null ? $r['parent_name'] : 'an earlier message'))
              . '</a>, earlier in the thread</span>';
    }
    echo '<div class="node" data-depth="' . (int)$depth . '">';
    echo '<div class="comment' . ($r['is_dev'] ? ' dev' : '') . '" id="m' . (int)$r['id'] . '">';
    echo '<div class="who">' . $who($r) . ' <span class="when">day ' . (int)$r['day'] . ', tick ' . (int)$r['tick'] . '</span>' . $note . '</div>';
    echo '<div class="comment-body">' . $body($r['body']) . '</div>';
    echo '</div>';
    if (!empty($kids[$id])) {
        $indent = $depth < FORUM_MAX_DEPTH;
        if ($indent) echo '<div class="kids">';
        foreach ($kids[$id] as $kid) forum_render($kid, $indent ? $depth + 1 : $depth, $byId, $kids, $opId, $thread, $who, $body);
        if ($indent) echo '</div>';
    }
    echo '</div>';
}
