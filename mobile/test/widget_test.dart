import 'dart:convert';

import 'package:aviator_round_lab/main.dart';
import 'package:aviator_round_lab/src/api.dart';
import 'package:aviator_round_lab/src/controller.dart';
import 'package:aviator_round_lab/src/screens/live_screen.dart';
import 'package:aviator_round_lab/src/screens/performance_screen.dart';
import 'package:aviator_round_lab/src/widgets.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:timezone/data/latest_all.dart' as tzdata;

import 'fixtures.dart';

/// Builds the app against a fake API. Realtime is disabled; nothing leaves the test.
Future<LabController> pumpApp(WidgetTester tester, {Map<String, Object> responses = const {}}) async {
  // A typical phone: 400 × 1300 logical pixels.
  tester.view.physicalSize = const Size(1000, 3250);
  tester.view.devicePixelRatio = 2.5;
  addTearDown(tester.view.reset);

  SharedPreferences.setMockInitialValues({});
  final routes = {...defaultResponses(), ...responses};
  final client = MockClient((request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    final body = routes[path];
    if (body == null) {
      return http.Response(jsonEncode({'message': 'Not found: $path'}), 404);
    }
    return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
  });

  final controller = LabController(api: ApiClient('http://lab.test', client: client), enableRealtime: false);
  addTearDown(controller.dispose);
  await tester.pumpWidget(AviatorRoundLabApp(controller: controller));
  await tester.runAsync(controller.init);
  await tester.pump();

  return controller;
}

Future<void> scrollTo(WidgetTester tester, Finder target, Type screen) async {
  await tester.scrollUntilVisible(
    target,
    300,
    scrollable: find.descendant(of: find.byType(screen), matching: find.byType(Scrollable)).first,
  );
}

Future<void> openTab(WidgetTester tester, String label) async {
  await tester.tap(find.descendant(of: find.byType(NavigationBar), matching: find.text(label)));
  await tester.pump();
  await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
  await tester.pump();
  await tester.pump();
}

void main() {
  setUpAll(tzdata.initializeTimeZones);

  testWidgets('Platforms lists Demo and shows SportPesa as unavailable', (tester) async {
    await pumpApp(tester);

    expect(find.text('Demo'), findsOneWidget);
    expect(find.text('SportPesa'), findsOneWidget);
    expect(find.text('Integration unavailable'), findsOneWidget);
    expect(find.text('No integration documentation or credentials have been supplied for this operator.'), findsOneWidget);
    expect(find.text('Sign in with operator'), findsNothing);
  });

  testWidgets('Selecting a demo room opens Live without claiming Live status', (tester) async {
    final lab = await pumpApp(tester);

    await tester.tap(find.text('Demo room 1'));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await tester.pump();

    expect(lab.selectedRoom?.streamId, 1);
    expect(lab.showLive, isFalse);
    expect(find.textContaining('Demo feed'), findsWidgets);
    expect(find.text('Historical flight-duration estimate'), findsOneWidget);
    expect(find.text('The historical median was'), findsOneWidget);
    expect(find.text('4.0 s'), findsOneWidget);
    expect(find.text('2.0 s – 7.5 s'), findsOneWidget);
    expect(find.textContaining('12.40x  Pink'), findsWidgets);
    await scrollTo(tester, find.text('Estimated time of next event above 7x'), LiveScreen);
    expect(find.text('Estimated time of next event above 7x'), findsOneWidget);
    expect(find.text('Next-round range forecast'), findsOneWidget);
  });

  testWidgets('Live shows elapsed flight time separately from the historical median', (tester) async {
    final flying = liveSnapshot(flying: true);
    await pumpApp(tester, responses: {'streams/1/live': flying});
    final lab = LabScope.of(tester.element(find.byType(HomeShell)));

    await tester.tap(find.text('Demo room 1'));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await tester.pump();

    expect(lab.live?.currentRound?.isFlying, isTrue);
    expect(find.text('The current flight has lasted'), findsOneWidget);
    expect(find.text('The historical median was'), findsOneWidget);
  });

  testWidgets('Forecasts show the exact target window in Dar es Salaam time', (tester) async {
    await pumpApp(tester);
    await tester.tap(find.text('Demo room 1'));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await openTab(tester, 'Forecasts');

    // 06:35Z is 09:35 in Africa/Dar_es_Salaam (UTC+3).
    expect(find.text('At least one pink round ends in this minute — during 09:35'), findsOneWidget);
    expect(find.textContaining('Window 09:35:00–09:36:00 (start inclusive, end exclusive)'), findsOneWidget);
    expect(find.text('Pending'), findsWidgets);
  });

  testWidgets('Performance compares against baseline and states when a rule is worse', (tester) async {
    await pumpApp(tester);
    await tester.tap(find.text('Demo room 1'));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await openTab(tester, 'Results');

    expect(find.textContaining('18 hits / 100 scored · hit rate 18.0% · ordinary windows 21.0% · -3.0 pts'), findsOneWidget);
    await scrollTo(tester, find.text('Historical flight-duration estimate'), PerformanceScreen);
    expect(find.text('Historical flight-duration estimate'), findsOneWidget);
    await scrollTo(tester, find.text('Next-round range (SHORT < 2.00x, MEDIUM 2.00x–9.99x, FAR ≥ 10.00x)'), PerformanceScreen);
    expect(find.text('Next-round range (SHORT < 2.00x, MEDIUM 2.00x–9.99x, FAR ≥ 10.00x)'), findsOneWidget);
    await scrollTo(tester, find.text('1.20x paper simulation'), PerformanceScreen);
    expect(find.text('Insufficient data.'), findsOneWidget);

    await tester.scrollUntilVisible(
      find.textContaining('Rule A — Pink'),
      -300,
      scrollable: find.descendant(of: find.byType(PerformanceScreen), matching: find.byType(Scrollable)).first,
    );
    await tester.tap(find.textContaining('Rule A — Pink'));
    await tester.pumpAndSettle();
    expect(find.text('Worse than baseline, but within normal random variation'), findsOneWidget);
    expect(find.text('Inspect misses'), findsOneWidget);
  });

  testWidgets('Server errors are shown, not hidden', (tester) async {
    SharedPreferences.setMockInitialValues({});
    final client = MockClient((_) async => http.Response('{"message":"boom"}', 500));
    final controller = LabController(api: ApiClient('http://lab.test', client: client), enableRealtime: false);
    addTearDown(controller.dispose);

    await tester.pumpWidget(AviatorRoundLabApp(controller: controller));
    await tester.runAsync(controller.init);
    await tester.pump();

    expect(find.text('boom'), findsOneWidget);
    expect(find.text('Retry'), findsOneWidget);
  });
}
