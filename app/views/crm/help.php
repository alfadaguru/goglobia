<?php
// app/views/crm/help.php — public help center (list/search + article reader).
@$SECURE or die('Access Denied!');
$d = $crmHelp ?? ['mode' => 'list', 'articles' => [], 'q' => ''];
?>
<div class="container my-5" style="max-width:760px">
  <?php if (($d['mode'] ?? 'list') === 'article'): $a = $d['article'] ?? null; ?>
    <a href="<?= root ?>help" class="text-sm text-violet-600 hover:underline inline-flex items-center gap-1 mb-3">
      <span class="material-symbols-outlined !text-[16px]">arrow_back</span> Help center</a>
    <?php if (!$a): ?>
      <div class="bg-white border border-gray-100 rounded-2xl p-8 text-center">
        <span class="material-symbols-outlined text-gray-300" style="font-size:40px">article</span>
        <h1 class="text-lg font-bold text-gray-900 mt-2">Article not found</h1>
        <p class="text-sm text-gray-500 mt-1">It may have been unpublished or moved.</p>
      </div>
    <?php else: ?>
      <article class="bg-white border border-gray-100 rounded-2xl p-6 md:p-8">
        <?php if (!empty($a['category'])): ?><div class="text-xs uppercase tracking-wide text-violet-500 mb-1"><?= htmlspecialchars((string) $a['category']) ?></div><?php endif; ?>
        <h1 class="text-2xl font-bold text-gray-900" style="text-wrap:balance"><?= htmlspecialchars((string) $a['title']) ?></h1>
        <div class="text-sm text-gray-700 mt-4 leading-relaxed whitespace-pre-wrap"><?= nl2br(htmlspecialchars((string) $a['body'])) ?></div>
      </article>
    <?php endif; ?>

  <?php else: ?>
    <div class="mb-5 text-center">
      <h1 class="text-2xl font-bold text-gray-900">How can we help?</h1>
      <p class="text-sm text-gray-500 mt-1">Search our help articles, or <a href="<?= root ?>support/tickets" class="text-violet-600 hover:underline">contact us</a>.</p>
    </div>
    <form method="get" action="<?= root ?>help" class="flex gap-2 mb-6">
      <input name="q" value="<?= htmlspecialchars((string) ($d['q'] ?? '')) ?>" placeholder="Search help…" class="flex-1 border border-gray-200 rounded-lg px-3 py-2.5 text-sm">
      <button class="text-sm font-semibold px-4 py-2.5 rounded-lg text-white" style="background:#6D4AE0">Search</button>
    </form>
    <?php if (empty($d['articles'])): ?>
      <div class="text-center text-sm text-gray-400 py-8"><?= !empty($d['q']) ? 'No articles match your search.' : 'No help articles yet.' ?></div>
    <?php else: ?>
      <div class="bg-white border border-gray-100 rounded-2xl overflow-hidden">
        <?php foreach ($d['articles'] as $a): ?>
          <a href="<?= root ?>help/<?= htmlspecialchars($a['slug']) ?>" class="block px-5 py-4 border-b border-gray-50 last:border-0 hover:bg-gray-50">
            <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars((string) $a['title']) ?></div>
            <?php if (!empty($a['category'])): ?><div class="text-xs text-gray-400 mt-0.5"><?= htmlspecialchars((string) $a['category']) ?></div><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>
