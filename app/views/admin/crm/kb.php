<?php
// app/views/admin/crm/kb.php — admin knowledge-base manager.
@$SECURE or die('Access Denied!');
$d = $crmKb ?? ['articles' => [], 'q' => '', 'can_edit' => false, 'edit' => null, 'csrf' => ''];
$e = $d['edit'] ?? null;
?>
<div class="container my-4">
  <?php if (isset($_SESSION['message'])): ?>
    <div class="mb-4 flex items-center gap-2 p-3 rounded-lg" style="<?= $_SESSION['message']['type'] === 'success' ? 'background:#dcfce7;color:#166534' : 'background:#fee2e2;color:#991b1b' ?>">
      <span class="material-symbols-outlined"><?= $_SESSION['message']['type'] === 'success' ? 'check_circle' : 'error' ?></span>
      <div><?= htmlspecialchars($_SESSION['message']['text']) ?></div>
    </div><?php unset($_SESSION['message']); ?>
  <?php endif; ?>

  <div class="mb-4 flex items-center justify-between gap-3 flex-wrap">
    <div class="flex items-center gap-3">
      <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">menu_book</span></span>
      <div><h1 class="text-xl font-bold text-gray-900">Knowledge base</h1>
        <p class="text-sm text-gray-500 mt-0.5">Help-center articles. Published ones appear at <code><?= root ?>help</code>.</p></div>
    </div>
    <form method="get" action="<?= root.admin ?>/crm/kb" class="flex gap-2">
      <input name="q" value="<?= htmlspecialchars($d['q']) ?>" placeholder="Search…" class="border border-gray-200 rounded-lg px-3 py-1.5 text-sm">
      <button class="text-sm px-3 py-1.5 rounded-lg border border-gray-200 text-gray-700">Search</button>
    </form>
  </div>

  <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
    <!-- List -->
    <div class="lg:col-span-2 bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($d['articles'])): ?>
        <div class="py-12 px-6 text-center">
          <span class="w-12 h-12 rounded-full bg-violet-50 flex items-center justify-center mx-auto"><span class="material-symbols-outlined text-violet-500" style="font-size:26px">menu_book</span></span>
          <h3 class="text-sm font-semibold text-gray-800 mt-2.5">No articles yet</h3>
          <p class="text-xs text-gray-500 mt-1 max-w-xs mx-auto">Write your first help-center article on the right. Published ones appear at <code class="bg-gray-100 rounded px-1"><?= root ?>help</code> for customers to self-serve.</p>
        </div>
      <?php else: foreach ($d['articles'] as $a): ?>
        <div class="flex items-center justify-between px-4 py-3 border-b border-gray-50 last:border-0">
          <div class="min-w-0">
            <div class="text-sm font-medium text-gray-900 truncate"><?= htmlspecialchars($a['title']) ?>
              <?php if (empty($a['published'])): ?><span class="text-[10px] bg-gray-100 text-gray-500 rounded px-1.5 py-0.5 ml-1">draft</span>
              <?php else: ?><span class="text-[10px] bg-green-100 text-green-700 rounded px-1.5 py-0.5 ml-1">published</span><?php endif; ?>
            </div>
            <div class="text-xs text-gray-400"><?= htmlspecialchars((string) ($a['category'] ?? '')) ?> · <?= (int) $a['views'] ?> views · /<?= htmlspecialchars($a['slug']) ?></div>
          </div>
          <div class="flex items-center gap-2 flex-shrink-0">
            <?php if (!empty($d['can_edit'])): ?><a class="text-xs text-violet-600 hover:underline" href="<?= root.admin ?>/crm/kb?edit=<?= (int) $a['id'] ?>">Edit</a>
            <form method="post" action="<?= root.admin ?>/crm/kb/delete" onsubmit="return confirm('Delete article?')">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="text-xs text-red-500 hover:underline">Delete</button>
            </form><?php endif; ?>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>

    <!-- Editor -->
    <?php if (!empty($d['can_edit'])): ?>
    <div class="bg-white border border-gray-100 rounded-xl p-5">
      <h2 class="text-sm font-semibold text-gray-900 mb-3"><?= $e ? 'Edit article' : 'New article' ?></h2>
      <form method="post" action="<?= root.admin ?>/crm/kb/save">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int) ($e['id'] ?? 0) ?>">
        <input name="title" required placeholder="Title" value="<?= htmlspecialchars((string) ($e['title'] ?? '')) ?>" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2">
        <input name="category" placeholder="Category (optional)" value="<?= htmlspecialchars((string) ($e['category'] ?? '')) ?>" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2">
        <textarea name="body" rows="10" required placeholder="Article body…" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2"><?= htmlspecialchars((string) ($e['body'] ?? '')) ?></textarea>
        <label class="flex items-center gap-2 text-sm mb-3"><input type="checkbox" name="published" value="1" <?= !empty($e['published']) ? 'checked' : '' ?>> Published (visible on the help center)</label>
        <button class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#6D4AE0"><?= $e ? 'Save changes' : 'Create article' ?></button>
        <?php if ($e): ?><a href="<?= root.admin ?>/crm/kb" class="text-sm text-gray-500 ml-2">Cancel</a><?php endif; ?>
      </form>
    </div>
    <?php endif; ?>
  </div>
</div>
