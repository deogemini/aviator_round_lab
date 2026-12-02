import 'package:flutter/material.dart';
import 'package:timezone/data/latest_all.dart' as tzdata;

import 'src/controller.dart';
import 'src/screens/auth_screen.dart';
import 'src/screens/forecasts_screen.dart';
import 'src/screens/history_screen.dart';
import 'src/screens/live_screen.dart';
import 'src/screens/performance_screen.dart';
import 'src/screens/platforms_screen.dart';
import 'src/screens/settings_screen.dart';
import 'src/widgets.dart';

void main() {
  tzdata.initializeTimeZones();
  final controller = LabController();
  runApp(AviatorRoundLabApp(controller: controller));
  controller.init();
}

class AviatorRoundLabApp extends StatelessWidget {
  const AviatorRoundLabApp({super.key, required this.controller});

  final LabController controller;

  @override
  Widget build(BuildContext context) {
    const seed = Color(0xFF6D28D9);

    return LabScope(
      controller: controller,
      child: MaterialApp(
        title: 'Aviator Round Lab',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(colorSchemeSeed: seed, useMaterial3: true),
        darkTheme: ThemeData(colorSchemeSeed: seed, brightness: Brightness.dark, useMaterial3: true),
        home: const AuthGate(),
      ),
    );
  }
}

/// Shows the sign-in screen until the user has a valid session.
class AuthGate extends StatelessWidget {
  const AuthGate({super.key});

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    if (!lab.authChecked) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }

    return lab.isSignedIn ? const HomeShell() : const AuthScreen();
  }
}

class HomeShell extends StatefulWidget {
  const HomeShell({super.key});

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  int _index = 0;

  static const _titles = ['Platforms', 'Live', 'Forecasts', 'History', 'Performance', 'Settings'];

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);
    final room = lab.selectedRoom;

    final pages = [
      PlatformsScreen(onRoomSelected: () => setState(() => _index = 1)),
      const LiveScreen(),
      const ForecastsScreen(),
      const HistoryScreen(),
      const PerformanceScreen(),
      const SettingsScreen(),
    ];

    return Scaffold(
      appBar: AppBar(
        title: Text(_titles[_index]),
        bottom: room == null
            ? null
            : PreferredSize(
                preferredSize: const Size.fromHeight(22),
                child: Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Text('${lab.selectedPlatform?.name ?? ''} · ${room.roomLabel} · ${lab.showLive ? 'Live' : lab.statusLabel}', style: Theme.of(context).textTheme.bodySmall),
                ),
              ),
      ),
      body: SafeArea(child: IndexedStack(index: _index, children: pages)),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _index,
        onDestinationSelected: (i) => setState(() => _index = i),
        labelBehavior: NavigationDestinationLabelBehavior.alwaysShow,
        destinations: const [
          NavigationDestination(icon: Icon(Icons.hub_outlined), label: 'Platforms'),
          NavigationDestination(icon: Icon(Icons.flight_takeoff), label: 'Live'),
          NavigationDestination(icon: Icon(Icons.schedule), label: 'Forecasts'),
          NavigationDestination(icon: Icon(Icons.history), label: 'History'),
          NavigationDestination(icon: Icon(Icons.analytics_outlined), label: 'Results'),
          NavigationDestination(icon: Icon(Icons.tune), label: 'Settings'),
        ],
      ),
    );
  }
}
