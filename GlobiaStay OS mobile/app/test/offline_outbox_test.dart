import 'package:flutter_test/flutter_test.dart';
import 'package:globiastay_os/core/local_store.dart';

// The LocalStore degrades to an in-memory queue when the native sqlite DB can't
// open (which is the case on a plain test host), so these exercise the real
// enqueue / ordering / per-invoice-count / remove semantics the SyncService and
// the UI badge rely on — without needing a device DB.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final store = LocalStore.instance;

  test('enqueue preserves FIFO order and counts', () async {
    // Clean any residue from a prior test run.
    for (final o in await store.pending()) {
      await store.remove(o.id);
    }
    expect(await store.pendingCount(), 0);

    await store.enqueue(OutboxItem(action: 'check_in', invoiceId: 'A1', payload: const {}, label: 'in A1'));
    await store.enqueue(OutboxItem(
        action: 'payment', invoiceId: 'A1', payload: const {'amount': 100, 'tender': 'cash'}, label: 'pay A1'));
    await store.enqueue(OutboxItem(action: 'check_out', invoiceId: 'B2', payload: const {}, label: 'out B2'));

    expect(await store.pendingCount(), 3);
    expect(await store.pendingCountFor('A1'), 2);
    expect(await store.pendingCountFor('B2'), 1);

    final list = await store.pending();
    // Oldest first — drain order.
    expect(list.map((o) => o.action).toList(), ['check_in', 'payment', 'check_out']);
    expect(list.first.invoiceId, 'A1');
  });

  test('payment carries an idempotency ref + amount payload', () async {
    for (final o in await store.pending()) {
      await store.remove(o.id);
    }
    await store.enqueue(OutboxItem(
      action: 'payment',
      invoiceId: 'INV9',
      payload: const {'amount': 54000, 'tender': 'cash'},
      ref: 'apipay:INV9:54000.00:cash',
      label: 'Payment 54000 (cash)',
    ));
    final item = (await store.pending()).single;
    expect(item.ref, 'apipay:INV9:54000.00:cash');
    expect(item.payload['amount'], 54000);
    expect(item.payload['tender'], 'cash');
  });

  test('remove drains a specific item, leaving the rest in order', () async {
    for (final o in await store.pending()) {
      await store.remove(o.id);
    }
    final id1 = await store.enqueue(OutboxItem(action: 'check_in', invoiceId: 'X', payload: const {}, label: 'x'));
    await store.enqueue(OutboxItem(action: 'check_out', invoiceId: 'Y', payload: const {}, label: 'y'));

    await store.remove(id1);
    final rest = await store.pending();
    expect(rest.length, 1);
    expect(rest.single.invoiceId, 'Y');
  });
}
