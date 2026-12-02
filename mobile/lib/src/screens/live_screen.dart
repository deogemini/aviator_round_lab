import 'package:flutter/material.dart';

import '../controller.dart';
import '../format.dart';
import '../models.dart';
import '../widgets.dart';

class LiveScreen extends StatelessWidget {
  const LiveScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    if (lab.selectedRoom == null) {
      return const NeedsRoom();
    }

    final live = lab.live;

    return RefreshIndicator(
      onRefresh: lab.refreshLive,
      child: ListView(
        padding: const EdgeInsets.only(bottom: 24),
        children: [
          if (lab.error != null) ErrorBanner(lab.error!, onRetry: lab.refreshLive),
          _StatusCard(lab: lab),
          if (live == null)
            const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator()))
          else ...[
            _CurrentRoundCard(lab: lab, live: live),
            _DurationEstimateCard(lab: lab, estimate: live.estimate),
            _RangeCard(estimate: live.estimate),
            _EventTimingCard(lab: lab, timing: live.eventTiming),
            _RecentRounds(lab: lab, rounds: live.recentRounds),
          ],
        ],
      ),
    );
  }
}

class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.lab});

  final LabController lab;

  @override
  Widget build(BuildContext context) {
    final live = lab.live;
    final stream = live?.stream;
    final age = lab.secondsSinceLastEvent;
    final colour = lab.showLive ? Colors.green : (live?.status.isFresh == true ? Colors.blue : Colors.grey);

    return SectionCard(
      title: '${stream?['platform_name'] ?? lab.selectedPlatform?.name ?? ''} · ${lab.selectedRoom!.roomLabel}',
      trailing: Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(color: colour.withValues(alpha: 0.15), borderRadius: BorderRadius.circular(20)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          Icon(Icons.circle, size: 10, color: colour),
          const SizedBox(width: 6),
          Text(lab.showLive ? 'Live' : lab.statusLabel, style: TextStyle(color: colour, fontWeight: FontWeight.w700)),
        ]),
      ),
      children: [
        LabeledValue('Data source', (stream?['source'] as String? ?? lab.selectedRoom!.source).toUpperCase()),
        LabeledValue('Last update', age == null ? 'No events yet' : '${lab.fmt.time(live!.status.lastReceivedAt)} (${age}s ago)'),
        LabeledValue('Push updates', lab.realtimeConnected ? 'Connected' : 'Polling every 4 s'),
        LabeledValue('Times shown in', lab.timezone),
      ],
    );
  }
}

class _CurrentRoundCard extends StatelessWidget {
  const _CurrentRoundCard({required this.lab, required this.live});

  final LabController lab;
  final LiveSnapshot live;

  @override
  Widget build(BuildContext context) {
    final round = live.currentRound;

    if (round == null) {
      return const SectionCard(title: 'Current round', children: [Text('Waiting for the first round…')]);
    }

    if (round.isFlying) {
      final started = round.startedAt;
      final elapsedMs = started == null ? null : lab.serverNow.difference(started).inMilliseconds;

      return SectionCard(
        title: 'Current round ${round.roundId}',
        subtitle: 'In flight',
        children: [
          Center(child: MultiplierChip(multiplier: round.currentMultiplier, colour: null, large: true)),
          const SizedBox(height: 8),
          LabeledValue('The current flight has lasted', elapsedMs == null ? 'Start time not supplied' : seconds(elapsedMs), emphasis: true),
          LabeledValue('Started at', lab.fmt.time(started, millis: true)),
        ],
      );
    }

    return SectionCard(
      title: 'Last round ${round.roundId}',
      subtitle: 'Closed — waiting for the next round',
      children: [
        Center(child: MultiplierChip(multiplier: round.finalMultiplier, colour: round.colour, large: true)),
        const SizedBox(height: 8),
        LabeledValue('Measured flight duration', round.durationMs == null ? 'Unavailable (no start/end timestamps)' : seconds(round.durationMs, digits: 2), emphasis: true),
        if (round.timeEstimated)
          LabeledValue('Round', '#${round.sequence ?? '?'} in order · time not recorded')
        else ...[
          LabeledValue('Ended at (provider)', lab.fmt.time(round.endedAt, millis: true)),
          LabeledValue('Received at', lab.fmt.time(round.receivedEndedAt, millis: true)),
        ],
      ],
    );
  }
}

class _DurationEstimateCard extends StatelessWidget {
  const _DurationEstimateCard({required this.lab, required this.estimate});

  final LabController lab;
  final Map<String, dynamic>? estimate;

  @override
  Widget build(BuildContext context) {
    final duration = estimate?['duration'] as Map<String, dynamic>?;

    return SectionCard(
      title: 'Historical flight-duration estimate',
      subtitle: 'Saved before the next round starts. Not a prediction of the exact crash second.',
      children: [
        if (duration == null)
          const Text('No estimate yet.')
        else if (duration['insufficient_data'] == true)
          Text('Insufficient data (${duration['sample_size']} prior rounds with a measured duration; need ${duration['minimum_sample']}).')
        else ...[
          LabeledValue('The historical median was', seconds(duration['median_ms'] as int?), emphasis: true),
          LabeledValue('Middle 50% of flights', '${seconds(duration['p25_ms'] as int?)} – ${seconds(duration['p75_ms'] as int?)}'),
          LabeledValue('Sample size', '${duration['sample_size']} rounds'),
          LabeledValue('Issued at', lab.fmt.time(DateTime.parse(estimate!['issued_at'] as String), millis: true)),
          LabeledValue('For round', estimate!['target_round_id'] as String? ?? 'the next round (not started yet)'),
          if (estimate!['state'] == 'unscored') LabeledValue('Status', 'Unscored: ${reasonLabel(estimate!['unscored_reason'] as String?)}'),
        ],
      ],
    );
  }
}

class _RangeCard extends StatelessWidget {
  const _RangeCard({required this.estimate});

  final Map<String, dynamic>? estimate;

  @override
  Widget build(BuildContext context) {
    final range = estimate?['range'] as Map<String, dynamic>?;
    final baseline = (range?['baseline'] as Map?)?.cast<String, dynamic>();
    final feature = (range?['feature'] as Map?)?.cast<String, dynamic>();

    Widget bars(String title, Map<String, dynamic>? probabilities) {
      if (probabilities == null) {
        return Text('$title: insufficient data');
      }
      return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
        for (final (key, label, colour) in [('SHORT', 'SHORT < 2.00x', 'blue'), ('MEDIUM', 'MEDIUM 2.00x–9.99x', 'purple'), ('FAR', 'FAR ≥ 10.00x', 'pink')])
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 2),
            child: Row(children: [
              SizedBox(width: 150, child: Text(label, style: const TextStyle(fontSize: 12))),
              Expanded(child: LinearProgressIndicator(value: (probabilities[key] as num).toDouble(), color: colourFor(colour), minHeight: 8)),
              SizedBox(width: 52, child: Text(percent(probabilities[key] as num, digits: 0), textAlign: TextAlign.right)),
            ]),
          ),
      ]);
    }

    return SectionCard(
      title: 'Next-round range forecast',
      subtitle: 'Probabilities saved before the round starts. Scored separately from flight duration.',
      children: [
        bars('Frequency baseline (n=${range?['baseline_n'] ?? 0})', baseline),
        const SizedBox(height: 8),
        bars('With streak, transition and volatility features (n=${range?['feature_n'] ?? 0})', feature),
      ],
    );
  }
}

class _EventTimingCard extends StatelessWidget {
  const _EventTimingCard({required this.lab, required this.timing});

  final LabController lab;
  final Map<String, dynamic>? timing;

  @override
  Widget build(BuildContext context) {
    final t = timing;

    return SectionCard(
      title: 'Estimated time of next event above 7x',
      subtitle: 'Second event time + gap between the last two events above 7.00x',
      children: [
        if (t == null)
          const Text('Waiting for two events above 7.00x with no feed gap between them.')
        else ...[
          LabeledValue('Estimated time', lab.fmt.time(DateTime.parse(t['predicted_at'] as String)), emphasis: true),
          LabeledValue('Median-interval baseline', t['baseline_predicted_at'] == null ? 'Insufficient data' : lab.fmt.time(DateTime.parse(t['baseline_predicted_at'] as String))),
          LabeledValue('Based on events at', '${lab.fmt.time(DateTime.parse(t['first_at'] as String))} and ${lab.fmt.time(DateTime.parse(t['second_at'] as String))}'),
          LabeledValue('Status', t['state'] == 'scored' ? 'Scored: error ${t['error_seconds']} s (baseline ${t['baseline_error_seconds'] ?? '—'} s)' : stateLabel(t['state'] as String)),
        ],
      ],
    );
  }
}

class _RecentRounds extends StatelessWidget {
  const _RecentRounds({required this.lab, required this.rounds});

  final LabController lab;
  final List<RoundInfo> rounds;

  @override
  Widget build(BuildContext context) {
    return SectionCard(
      title: 'Recent rounds',
      children: [
        if (rounds.isEmpty) const Text('No completed rounds yet.'),
        Wrap(spacing: 6, runSpacing: 6, children: [
          for (final r in rounds) MultiplierChip(multiplier: r.finalMultiplier, colour: r.colour),
        ]),
      ],
    );
  }
}
