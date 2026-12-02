import 'package:flutter/material.dart';

import '../api.dart';
import '../controller.dart';
import '../format.dart';
import '../models.dart';
import '../widgets.dart';

class ForecastsScreen extends StatefulWidget {
  const ForecastsScreen({super.key});

  @override
  State<ForecastsScreen> createState() => _ForecastsScreenState();
}

class _ForecastsScreenState extends State<ForecastsScreen> {
  String _state = 'pending';
  List<ForecastInfo> _forecasts = [];
  String? _error;
  bool _loading = false;
  int? _loadedFor;
  int _loadedVersion = -1;

  Future<void> _load(LabController lab) async {
    final room = lab.selectedRoom;
    if (room == null) {
      return;
    }
    setState(() => _loading = true);
    try {
      final response = (await lab.api.get('streams/${room.streamId}/forecasts', {'state': _state})) as Map<String, dynamic>;
      _forecasts = (response['data'] as List).map((f) => ForecastInfo(f as Map<String, dynamic>)).toList();
      _error = null;
    } on ApiException catch (e) {
      _error = e.message;
    }
    _loadedFor = room.streamId;
    _loadedVersion = lab.dataVersion;
    if (mounted) {
      setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    if (lab.selectedRoom == null) {
      return const NeedsRoom();
    }

    if (!_loading && (_loadedFor != lab.selectedRoom!.streamId || _loadedVersion != lab.dataVersion)) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _load(lab));
    }

    return Column(children: [
      Padding(
        padding: const EdgeInsets.all(8),
        child: SegmentedButton<String>(
          showSelectedIcon: false,
          segments: const [
            ButtonSegment(value: 'pending', label: Text('Pending')),
            ButtonSegment(value: 'hit', label: Text('Hit')),
            ButtonSegment(value: 'miss', label: Text('Miss')),
            ButtonSegment(value: 'unscored', label: Text('Unscored')),
          ],
          selected: {_state},
          onSelectionChanged: (s) {
            setState(() => _state = s.first);
            _load(lab);
          },
        ),
      ),
      if (_error != null) ErrorBanner(_error!, onRetry: () => _load(lab)),
      Expanded(
        child: RefreshIndicator(
          onRefresh: () => _load(lab),
          child: _forecasts.isEmpty
              ? ListView(children: [Padding(padding: const EdgeInsets.all(24), child: Text(_loading ? 'Loading…' : 'No ${stateLabel(_state).toLowerCase()} forecasts.'))])
              : ListView.builder(
                  itemCount: _forecasts.length,
                  itemBuilder: (context, i) => _ForecastTile(lab: lab, forecast: _forecasts[i]),
                ),
        ),
      ),
    ]);
  }
}

/// Plain-language description of what counts as a hit, e.g. "Pink forecast during 09:35".
String forecastHeadline(LabController lab, ForecastInfo f) {
  if (f.isClockWindow) {
    final start = f.windowStartsAt!;
    final end = f.windowEndsAt!;
    final oneMinute = end.difference(start).inMinutes == 1;
    final when = oneMinute ? 'during ${lab.fmt.minute(start)}' : 'between ${lab.fmt.minute(start)} and ${lab.fmt.minute(end.subtract(const Duration(minutes: 1)))} (inclusive)';
    return '${_capitalise(f.targetDescription)} — $when';
  }
  return '${_capitalise(f.targetDescription)} after round ${f.anchorRound?.roundId ?? '?'}';
}

String _capitalise(String text) => text.isEmpty ? text : '${text[0].toUpperCase()}${text.substring(1)}';

class _ForecastTile extends StatelessWidget {
  const _ForecastTile({required this.lab, required this.forecast});

  final LabController lab;
  final ForecastInfo forecast;

  @override
  Widget build(BuildContext context) {
    final f = forecast;
    final window = f.isClockWindow
        ? 'Window ${lab.fmt.window(f.windowStartsAt, f.windowEndsAt)} (start inclusive, end exclusive)'
        : 'Horizon: next ${f.horizonRounds} completed round(s)';

    return Card(
      margin: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      child: ListTile(
        title: Text(forecastHeadline(lab, f), style: const TextStyle(fontWeight: FontWeight.w600)),
        subtitle: Text('${f.ruleTitle} · v${f.ruleVersion}${f.variant != null ? ' · ${f.variant}' : ''}\n$window'
            '${lab.selectedOrderOnly ? '\nImported history (replay)' : '\nIssued ${lab.fmt.time(f.issuedAt)}'}'
            '${f.unscoredReason != null ? '\n${reasonLabel(f.unscoredReason)}' : ''}'),
        isThreeLine: true,
        trailing: StateChip(f.state),
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ForecastDetailScreen(lab: lab, forecastId: f.id))),
      ),
    );
  }
}

class ForecastDetailScreen extends StatelessWidget {
  const ForecastDetailScreen({super.key, required this.lab, required this.forecastId});

  final LabController lab;
  final int forecastId;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('Forecast #$forecastId')),
      body: FutureBuilder<dynamic>(
        future: lab.api.get('forecasts/$forecastId'),
        builder: (context, snapshot) {
          if (snapshot.hasError) {
            return Center(child: Text(snapshot.error.toString()));
          }
          if (!snapshot.hasData) {
            return const Center(child: CircularProgressIndicator());
          }

          final json = snapshot.data as Map<String, dynamic>;
          final f = ForecastInfo(json['forecast'] as Map<String, dynamic>);
          final triggers = json['triggers'] as List;
          final windowRounds = (json['window_rounds'] as List).map((r) => RoundInfo(r as Map<String, dynamic>)).toList();

          return ListView(children: [
            SectionCard(
              title: forecastHeadline(lab, f),
              trailing: StateChip(f.state),
              children: [
                LabeledValue('Rule', '${f.ruleTitle} (v${f.ruleVersion})'),
                if (f.variant != null) LabeledValue('Variant', f.variant!),
                LabeledValue('Trigger', f.rule['trigger'] as String),
                LabeledValue('Target', f.rule['target'] as String),
                LabeledValue('Window', f.rule['window'] as String),
                if (f.isClockWindow) LabeledValue('Exact window', '${lab.fmt.dateTime(f.windowStartsAt)} → ${lab.fmt.time(f.windowEndsAt)} (end exclusive)'),
                LabeledValue('Issued at', lab.fmt.dateTime(f.issuedAt)),
                LabeledValue('Scored at', lab.fmt.dateTime(f.scoredAt)),
                if (f.unscoredReason != null) LabeledValue('Unscored because', reasonLabel(f.unscoredReason)),
                for (final assumption in (f.rule['assumptions'] as List)) Padding(padding: const EdgeInsets.only(top: 4), child: Text('Assumption: $assumption', style: const TextStyle(fontStyle: FontStyle.italic))),
              ],
            ),
            SectionCard(
              title: 'Triggers (${triggers.length})',
              children: [
                if (triggers.isEmpty) const Text('Scheduled forecast — no round trigger.'),
                for (final t in triggers)
                  Row(children: [
                    MultiplierChip(multiplier: (t as Map)['multiplier'] as String, colour: ((t['round'] as Map)['colour']) as String?),
                    const SizedBox(width: 8),
                    Text('${(t['round'] as Map)['round_id']} ended ${lab.fmt.time(DateTime.parse(t['triggered_at'] as String), millis: true)}'),
                  ]),
              ],
            ),
            SectionCard(
              title: 'Rounds in the target window (${windowRounds.length})',
              subtitle: f.state == 'pending' ? 'Window not finished yet.' : null,
              children: [
                for (final r in windowRounds)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 2),
                    child: Row(children: [
                      MultiplierChip(multiplier: r.finalMultiplier, colour: r.colour),
                      const SizedBox(width: 8),
                      Text('${r.roundId} · ${lab.fmt.time(r.endedAt, millis: true)}'),
                      if (f.matchedRound?.roundId == r.roundId) const Text('  ← match', style: TextStyle(fontWeight: FontWeight.bold)),
                    ]),
                  ),
              ],
            ),
          ]);
        },
      ),
    );
  }
}
