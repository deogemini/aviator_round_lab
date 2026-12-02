import 'dart:convert';

import 'package:aviator_round_lab/main.dart';
import 'package:aviator_round_lab/src/api.dart';
import 'package:aviator_round_lab/src/controller.dart';
import 'package:aviator_round_lab/src/screens/live_screen.dart';
import 'package:aviator_round_lab/src/screens/performance_screen.dart';
import 'package:aviator_round_lab/src/token_store.dart';
import 'package:aviator_round_lab/src/widgets.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:timezone/data/latest_all.dart' as tzdata;

import 'fixtures.dart';

/// Every request the fake server received: "METHOD path".
final requests = <String>[];

/// Builds the app against a fake API. Realtime is disabled; nothing leaves the test.
/// Like the real server, the fake rejects lab endpoints without a bearer token.
Future<LabController> pumpApp(WidgetTester tester, {Map<String, Object> responses = const {}, String? storedToken = 'stored-token', TokenStore? tokens}) async {
  // A typical phone: 400 × 1300 logical pixels.
  tester.view.physicalSize = const Size(1000, 3250);
  tester.view.devicePixelRatio = 2.5;
  addTearDown(tester.view.reset);

  SharedPreferences.setMockInitialValues({});
  requests.clear();
  final routes = {...defaultResponses(), ...responses};
  final client = MockClient((request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    requests.add('${request.method} $path');
    final public = path == 'auth/login' || path == 'auth/register';

    if (!public && request.headers['Authorization'] == null) {
      return http.Response(jsonEncode({'message': 'Unauthenticated.'}), 401);
    }

    final body = routes[path];
    if (body == null) {
      return http.Response(jsonEncode({'message': 'Not found: $path'}), 404);
    }
    if (body is Reply) {
      return http.Response(jsonEncode(body.body), body.status, headers: {'content-type': 'application/json'});
    }
    return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
  });

  final controller = LabController(
    api: ApiClient('http://lab.test', client: client),
    tokens: tokens ?? MemoryTokenStore(storedToken),
    enableRealtime: false,
  );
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
    await pumpApp(tester, responses: {'platforms': const Reply(500, {'message': 'boom'})});

    expect(find.text('boom'), findsOneWidget);
    expect(find.text('Retry'), findsOneWidget);
  });

  group('Authentication', () {
    Future<void> settle(WidgetTester tester) async {
      await tester.pump();
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
      await tester.pump();
      await tester.pump();
    }

    testWidgets('Without a stored token the sign-in screen is shown and no lab data is requested', (tester) async {
      await pumpApp(tester, storedToken: null);

      expect(find.text('Sign in to your lab account'), findsOneWidget);
      expect(find.byType(NavigationBar), findsNothing);
      expect(requests.where((r) => !r.contains('auth/')), isEmpty);
    });

    testWidgets('Signing in stores the token and opens the app', (tester) async {
      final store = MemoryTokenStore();
      final lab = await pumpApp(tester, storedToken: null, tokens: store);

      await tester.enterText(find.byKey(const Key('email')), 'amina@example.test');
      await tester.enterText(find.byKey(const Key('password')), 'secret123');
      await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
      await settle(tester);

      expect(store.token, 'new-token');
      expect(lab.isSignedIn, isTrue);
      expect(lab.user?.name, 'Amina');
      expect(find.byType(NavigationBar), findsOneWidget);
      expect(find.text('Demo'), findsOneWidget);
      expect(requests, contains('POST auth/login'));
    });

    testWidgets('Wrong credentials show the server message and stay on sign-in', (tester) async {
      final lab = await pumpApp(tester, storedToken: null, responses: {
        'auth/login': const Reply(422, {
          'message': 'These credentials do not match our records.',
          'errors': {'email': ['These credentials do not match our records.']},
        }),
      });

      await tester.enterText(find.byKey(const Key('email')), 'amina@example.test');
      await tester.enterText(find.byKey(const Key('password')), 'wrong');
      await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
      await settle(tester);

      expect(lab.isSignedIn, isFalse);
      expect(find.text('These credentials do not match our records.'), findsOneWidget);
    });

    testWidgets('Registration validates locally before calling the server', (tester) async {
      await pumpApp(tester, storedToken: null);

      await tester.tap(find.text('New here? Create an account'));
      await tester.pump();
      await tester.enterText(find.byKey(const Key('name')), 'Amina');
      await tester.enterText(find.byKey(const Key('email')), 'not-an-email');
      await tester.enterText(find.byKey(const Key('password')), 'short');
      await tester.enterText(find.byKey(const Key('confirm')), 'different');
      await tester.tap(find.widgetWithText(FilledButton, 'Create account'));
      await tester.pump();

      expect(find.text('Enter a valid email address.'), findsOneWidget);
      expect(find.text('Use at least 8 characters with letters and numbers.'), findsOneWidget);
      expect(find.text('The passwords do not match.'), findsOneWidget);
      expect(requests, isNot(contains('POST auth/register')));
    });

    testWidgets('Registration creates the account and signs in; server field errors are shown', (tester) async {
      final lab = await pumpApp(tester, storedToken: null, responses: {
        'auth/register': const Reply(422, {
          'message': 'An account with this email already exists.',
          'errors': {'email': ['An account with this email already exists.']},
        }),
      });

      await tester.tap(find.text('New here? Create an account'));
      await tester.pump();
      await tester.enterText(find.byKey(const Key('name')), 'Amina');
      await tester.enterText(find.byKey(const Key('email')), 'amina@example.test');
      await tester.enterText(find.byKey(const Key('password')), 'secret123');
      await tester.enterText(find.byKey(const Key('confirm')), 'secret123');
      await tester.tap(find.widgetWithText(FilledButton, 'Create account'));
      await settle(tester);

      expect(lab.isSignedIn, isFalse);
      expect(find.text('An account with this email already exists.'), findsOneWidget);
    });

    testWidgets('Successful registration signs the new user in', (tester) async {
      final lab = await pumpApp(tester, storedToken: null);

      await tester.tap(find.text('New here? Create an account'));
      await tester.pump();
      await tester.enterText(find.byKey(const Key('name')), 'Amina');
      await tester.enterText(find.byKey(const Key('email')), 'amina@example.test');
      await tester.enterText(find.byKey(const Key('password')), 'secret123');
      await tester.enterText(find.byKey(const Key('confirm')), 'secret123');
      await tester.tap(find.widgetWithText(FilledButton, 'Create account'));
      await settle(tester);

      expect(lab.isSignedIn, isTrue);
      expect(lab.isAdmin, isTrue);
      expect(requests, contains('POST auth/register'));
    });

    testWidgets('An expired token returns the user to sign-in', (tester) async {
      final store = MemoryTokenStore('expired');
      final lab = await pumpApp(tester, tokens: store, responses: {'auth/me': const Reply(401, {'message': 'Unauthenticated.'})});

      expect(lab.isSignedIn, isFalse);
      expect(find.text('Sign in to your lab account'), findsOneWidget);
    });

    testWidgets('A session revoked mid-use signs the user out', (tester) async {
      final store = MemoryTokenStore('stored-token');
      final lab = await pumpApp(tester, tokens: store, responses: {'streams/1/live': const Reply(401, {'message': 'Unauthenticated.'})});

      await tester.tap(find.text('Demo room 1'));
      await settle(tester);

      expect(lab.isSignedIn, isFalse);
      expect(store.token, isNull);
      expect(find.text('Sign in to your lab account'), findsOneWidget);
    });

    testWidgets('Sign out from Settings clears the token', (tester) async {
      final store = MemoryTokenStore('stored-token');
      final lab = await pumpApp(tester, tokens: store);

      await openTab(tester, 'Settings');
      expect(find.text('Administrator'), findsOneWidget);
      await tester.tap(find.widgetWithText(OutlinedButton, 'Sign out'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Sign out'));
      await settle(tester);

      expect(requests, contains('POST auth/logout'));
      expect(store.token, isNull);
      expect(lab.isSignedIn, isFalse);
      expect(find.text('Sign in to your lab account'), findsOneWidget);
    });

    testWidgets('Members see settings as read-only', (tester) async {
      await pumpApp(tester, responses: {'auth/me': {'data': userJson(admin: false)}});

      await openTab(tester, 'Settings');

      expect(find.text('Member'), findsOneWidget);
      expect(find.text('Only the lab administrator can change this.'), findsOneWidget);
      final saveLookback = tester.widget<OutlinedButton>(find.widgetWithText(OutlinedButton, 'Save lookback'));
      expect(saveLookback.onPressed, isNull);
    });
  });

  group('Import round history', () {
    Future<void> openImport(WidgetTester tester) async {
      await tester.tap(find.byKey(const Key('open-import')));
      await tester.pumpAndSettle();
    }

    testWidgets('Admins can paste the history strip and see a preview before importing', (tester) async {
      await pumpApp(tester);
      expect(find.text('Imported history'), findsOneWidget);

      await openImport(tester);
      await tester.enterText(find.byKey(const Key('import-text')), '9.72x 1.89x 1.40x 12.41x 2.26x');
      await tester.pump();

      expect(find.text('5 rounds: 2 blue · 2 purple · 1 pink'), findsOneWidget);
      expect(find.text('Import 5 rounds'), findsOneWidget);

      await tester.tap(find.byKey(const Key('import-submit')));
      await tester.pump();
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
      await tester.pump();
      await tester.pump();

      expect(requests, contains('POST imports/rounds'));
      expect(find.text('New rounds added'), findsOneWidget);
    });

    testWidgets('Values that are not multipliers block the import', (tester) async {
      await pumpApp(tester);
      await openImport(tester);

      await tester.enterText(find.byKey(const Key('import-text')), '9.72x 0.50x hello');
      await tester.pump();

      expect(find.text('Not multipliers: 0.50, hello'), findsOneWidget);
      final button = tester.widget<FilledButton>(find.byKey(const Key('import-submit')));
      expect(button.onPressed, isNull);
    });

    testWidgets('Server validation messages are shown', (tester) async {
      await pumpApp(tester, responses: {
        'imports/rounds': const Reply(422, {
          'message': 'bad',
          'errors': {'text': ['Paste at most 2000 values at a time.']},
        }),
      });
      await openImport(tester);

      await tester.enterText(find.byKey(const Key('import-text')), '2.00x 3.00x');
      await tester.pump();
      await tester.tap(find.byKey(const Key('import-submit')));
      await tester.pump();
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
      await tester.pump();

      expect(find.text('Paste at most 2000 values at a time.'), findsOneWidget);
    });

    testWidgets('Members cannot import', (tester) async {
      await pumpApp(tester, responses: {'auth/me': {'data': userJson(admin: false)}});

      expect(find.byKey(const Key('open-import')), findsNothing);
      expect(find.text('Only the lab administrator can import history.'), findsOneWidget);
    });
  });
}
