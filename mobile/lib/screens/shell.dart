import 'package:material_ui/material_ui.dart';

import '../core/alerts.dart';
import '../core/i18n.dart';
import '../core/session.dart';
import '../core/updater.dart';
import 'attendance.dart';
import 'dashboard.dart';
import 'deliveries.dart';
import 'face_kiosk.dart';
import 'me.dart';
import 'member.dart';
import 'purchases.dart';
import 'requests.dart';
import 'tasks.dart';
import 'team.dart';
import 'switch_account.dart';
import 'today.dart';
import 'waiter.dart';
import 'wallet.dart';

class NavTab {
  final String label;
  final IconData icon;
  final Widget Function() page;
  NavTab(this.label, this.icon, this.page);
}

/// Bottom navigation built only from what this person may use.
List<NavTab> tabsFor(Session s) {
  // owners, partners, vendors, premium members: their card + commission, wallet, me
  if (s.me?['account_type'] == 'MEMBER') {
    return [
      NavTab('My card', Icons.qr_code_2, () => const MemberScreen()),
      NavTab('Wallet', Icons.account_balance_wallet_outlined, () => const WalletScreen()),
      NavTab('Me', Icons.person_outline, () => const MeScreen()),
    ];
  }
  // ordered by importance; workers end up with Today · Tasks · Attendance · Me
  final tabs = <NavTab>[NavTab('Today', Icons.today, () => const TodayScreen())];
  // waiters take orders at their tables; the branch phone (cashier / manager) scans faces for attendance
  if (s.me?['waiter'] == true) tabs.add(NavTab('Tables', Icons.table_restaurant, () => const WaiterScreen()));
  if (s.me?['face_kiosk'] == true) tabs.add(NavTab('Face', Icons.face_retouching_natural, () => const FaceKioskScreen()));
  if (s.can('reports.management')) tabs.add(NavTab('Dashboard', Icons.insights, () => const DashboardScreen()));
  final reqPerms = ['req.create.food_order', 'req.create.raw_material', 'req.create.supplies', 'req.create.equipment', 'req.create.repair', 'req.create.purchase', 'req.create.transfer', 'req.fulfil', 'req.receive', 'approvals.act', 'purchase.manage'];
  if (s.canAny(reqPerms) || s.groupWide) tabs.add(NavTab('Requests', Icons.inventory_2_outlined, () => const RequestsScreen()));
  if (s.canAny(['attendance.team_view', 'tasks.assign', 'teams.view'])) tabs.add(NavTab('Team', Icons.groups, () => const TeamScreen()));
  if (s.can('tasks.view_own')) tabs.add(NavTab('Tasks', Icons.checklist, () => const TasksScreen()));
  if (s.can('purchase.buy')) tabs.add(NavTab('Purchases', Icons.shopping_cart_outlined, () => const PurchasesScreen()));
  if (s.can('dispatch.drive')) tabs.add(NavTab('Deliveries', Icons.local_shipping_outlined, () => const DeliveriesScreen()));
  if (s.canAny(['attendance.self', 'shifts.view_own'])) tabs.add(NavTab('Attendance', Icons.access_time, () => const AttendanceScreen()));
  tabs.add(NavTab('Me', Icons.person_outline, () => const MeScreen()));
  return tabs;
}

class Shell extends StatefulWidget {
  const Shell({super.key});
  @override
  State<Shell> createState() => _ShellState();
}

class _ShellState extends State<Shell> with WidgetsBindingObserver {
  int index = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    Alerts.start(); // sound for new tasks and notifications
    // a newer app on the server: offer it once after sign-in (also in Me / More → "New version")
    Updater.check().then((_) {
      if (!mounted || !Updater.available) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        duration: const Duration(seconds: 12),
        content: Text('${t('New version')} ${Updater.latest!.version} ${t('is ready')}'),
        action: SnackBarAction(label: t('Update'), onPressed: () => Updater.run(context)),
      ));
    });
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) Alerts.check();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    Alerts.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    var tabs = tabsFor(Session.I);
    List<NavTab> extra = [];
    if (tabs.length > 5) {
      // keep 4 + "More" so workers never see a crowded bar
      extra = tabs.sublist(4, tabs.length - 1);
      tabs = [...tabs.sublist(0, 4), NavTab('More', Icons.menu, () => MeScreen(extraTabs: extra))];
    }
    if (index >= tabs.length) index = 0;
    final current = tabs[index];
    return Scaffold(
      body: Session.I.switched || Session.I.me?['demo'] == true
          ? Column(children: [
              const SwitchedBar(),
              if (Session.I.me?['demo'] == true)
                Container(
                  width: double.infinity,
                  color: Colors.purple.shade100,
                  padding: EdgeInsets.fromLTRB(12, Session.I.switched ? 4 : MediaQuery.of(context).padding.top + 4, 12, 4),
                  child: Text('🧪 ${t('DEMO DATABASE — test data only')}', style: TextStyle(color: Colors.purple.shade900, fontWeight: FontWeight.w800, fontSize: 12)),
                ),
              Expanded(child: MediaQuery.removePadding(context: context, removeTop: true, child: current.page())),
            ])
          : current.page(),
      bottomNavigationBar: NavigationBar(
        selectedIndex: index,
        onDestinationSelected: (i) => setState(() => index = i),
        destinations: [for (final tb in tabs) NavigationDestination(icon: Icon(tb.icon), label: t(tb.label))],
      ),
    );
  }
}
