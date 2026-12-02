import 'package:flutter/material.dart';

import '../controller.dart';
import '../format.dart';
import '../widgets.dart';
import 'forecasts_screen.dart';

class PerformanceScreen extends StatefulWidget {
  const PerformanceScreen({super.key});

  @override
  State<PerformanceScreen> createState() => _PerformanceScreenState();
}

class _PerformanceScreenState extends State<PerformanceScreen> {
  Future<dynamic>? _report;
  int? _loadedFor;

  void _reload(LabController lab) {
    setState(() {
      _loadedFor = lab.selectedRoom!.streamId;
      _report = lab.api.get('streams/${lab.selectedRoom!.streamId}/performance');
    });
  }

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    if (lab.selectedRoom == null) {
      return const NeedsRoom();
    }
    if (_loadedFor != lab.selectedRoom!.streamId) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _reload(lab));
    }

    return FutureBuilder<dynamic>(
      future: _report,
      builder: (context, snapshot) {
        if (snapshot.hasError) {
          return ErrorBanner(snapshot.error.toString(), onRetry: () => _reload(lab));
        }
        if (!snapshot.hasData) {
          return const Center(child: CircularProgressIndicator());
        }

        final report = snapshot.data as Map<String, dynamic>;
        final rules = (report['rules'] as List).cast<Map<String, dynamic>>();

        return RefreshIndicator(
          onRefresh: () async => _reload(lab),
          child: ListView(padding: const EdgeInsets.only(bottom: 24), children: [
            Padding(
              padding: const EdgeInsets.all(12),
              child: Text('${report['source_label']}. Demo, replay and live statistics are always kept separate. '
                  'Comparisons need at least ${report['minimum_scored_for_comparison']} scored forecasts.'),
            ),
            const _Heading('Multiplier and colour forecasts'),
            for (final rule in rules) _RuleCard(lab: lab, rule: rule),
            const _Heading('Timing (scored separately, in seconds)'),
            _DurationCard(duration: report['duration'] as Map<String, dynamic>),
            _EventTimingCard(timing: report['event_timing'] as Map<String, dynamic>),
            const _Heading('Next-round range'),
            _RangeCard(range: report['range'] as Map<String, dynamic>),
            const _Heading('1.20x paper simulation'),
            _SimulationCard(simulation: report['simulation'] as Map<String, dynamic>?),
          ]),
        );
      },
    );
  }
}

class _Heading extends StatelessWidget {
  const _Heading(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.fromLTRB(14, 16, 14, 4),
        child: Text(text, style: Theme.of(context).textTheme.titleLarge),
      );
}

class _RuleCard extends StatelessWidget {
  const _RuleCard({required this.lab, required this.rule});

  final LabController lab;
  final Map<String, dynamic> rule;

  @override
  Widget build(BuildContext context) {
    final variants = (rule['variants'] as List).cast<Map<String, dynamic>>();
    final all = variants.first;
    final enabled = rule['enabled'] as bool;

    return Card(
      margin: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      child: ExpansionTile(
        title: Text('${rule['title']} · v${rule['version']}', style: const TextStyle(fontWeight: FontWeight.w600)),
        subtitle: Text(rule['not_applicable'] as String? ?? (enabled ? _summary(all) : (rule['disabled_reason'] as String? ?? 'Disabled'))),
        childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
        expandedCrossAxisAlignment: CrossAxisAlignment.start,
        children: [
          LabeledValue('Trigger', rule['trigger'] as String),
          LabeledValue('Target', rule['target'] as String),
          LabeledValue('Window', rule['window'] as String),
          LabeledValue('Baseline', rule['baseline_description'] as String),
          for (final a in (rule['assumptions'] as List)) Text('Assumption: $a', style: const TextStyle(fontStyle: FontStyle.italic)),
          const SizedBox(height: 8),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              columnSpacing: 14,
              headingRowHeight: 32,
              dataRowMinHeight: 28,
              dataRowMaxHeight: 40,
              columns: const [
                DataColumn(label: Text('Variant')),
                DataColumn(label: Text('Triggers'), numeric: true),
                DataColumn(label: Text('Forecasts'), numeric: true),
                DataColumn(label: Text('Hits'), numeric: true),
                DataColumn(label: Text('Misses'), numeric: true),
                DataColumn(label: Text('Unscored'), numeric: true),
                DataColumn(label: Text('Hit rate'), numeric: true),
                DataColumn(label: Text('Baseline'), numeric: true),
                DataColumn(label: Text('Difference'), numeric: true),
              ],
              rows: [
                for (final v in variants)
                  DataRow(cells: [
                    DataCell(Text(v['variant'] as String)),
                    DataCell(Text('${v['triggers']}')),
                    DataCell(Text('${v['forecasts']}')),
                    DataCell(Text('${v['hits']}')),
                    DataCell(Text('${v['misses']}')),
                    DataCell(Text('${v['unscored']}')),
                    DataCell(Text(percent(v['hit_rate'] as num?))),
                    DataCell(Text(percent(v['baseline_rate'] as num?))),
                    DataCell(Text(signedPoints(v['difference_pp'] as num?), style: TextStyle(color: _diffColour(v['difference_pp'] as num?), fontWeight: FontWeight.w600))),
                  ]),
              ],
            ),
          ),
          const SizedBox(height: 6),
          Text(all['verdict'] as String, style: TextStyle(color: _diffColour(all['difference_pp'] as num?), fontWeight: FontWeight.w600)),
          const SizedBox(height: 6),
          Wrap(spacing: 8, children: [
            OutlinedButton(onPressed: () => _openList(context, 'hit'), child: const Text('Inspect hits')),
            OutlinedButton(onPressed: () => _openList(context, 'miss'), child: const Text('Inspect misses')),
          ]),
        ],
      ),
    );
  }

  String _summary(Map<String, dynamic> v) {
    final scored = v['scored'] as int;
    if (scored == 0) {
      return '${v['forecasts']} forecasts · none scored yet';
    }
    return '${v['hits']} hits / $scored scored · hit rate ${percent(v['hit_rate'] as num?)} · ordinary windows ${percent(v['baseline_rate'] as num?)} · ${signedPoints(v['difference_pp'] as num?)}';
  }

  Color? _diffColour(num? pp) => pp == null ? null : (pp < 0 ? const Color(0xFFDC2626) : const Color(0xFF16A34A));

  void _openList(BuildContext context, String state) {
    Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => _RuleForecastList(lab: lab, ruleCode: rule['code'] as String, title: rule['title'] as String, state: state),
    ));
  }
}

class _RuleForecastList extends StatelessWidget {
  const _RuleForecastList({required this.lab, required this.ruleCode, required this.title, required this.state});

  final LabController lab;
  final String ruleCode;
  final String title;
  final String state;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('${stateLabel(state)}s · $title')),
      body: FutureBuilder<dynamic>(
        future: lab.api.get('streams/${lab.selectedRoom!.streamId}/forecasts', {'state': state, 'rule': ruleCode}),
        builder: (context, snapshot) {
          if (!snapshot.hasData) {
            return Center(child: snapshot.hasError ? Text(snapshot.error.toString()) : const CircularProgressIndicator());
          }
          final items = ((snapshot.data as Map)['data'] as List).cast<Map<String, dynamic>>();
          if (items.isEmpty) {
            return const Center(child: Text('None yet.'));
          }
          return ListView(children: [
            for (final f in items)
              ListTile(
                title: Text(f['target_description'] as String),
                subtitle: Text(f['kind'] == 'clock_minute'
                    ? 'Window ${lab.fmt.window(DateTime.parse(f['window_starts_at'] as String), DateTime.parse(f['window_ends_at'] as String))}'
                    : 'Next ${f['horizon_rounds']} round(s) after ${(f['anchor_round'] as Map?)?['round_id'] ?? '?'}'),
                trailing: StateChip(f['state'] as String),
                onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ForecastDetailScreen(lab: lab, forecastId: f['id'] as int))),
              ),
          ]);
        },
      ),
    );
  }
}

class _DurationCard extends StatelessWidget {
  const _DurationCard({required this.duration});

  final Map<String, dynamic> duration;

  @override
  Widget build(BuildContext context) {
    final status = duration['status'] as String;
    final hist = duration['historical_only'] as Map<String, dynamic>;
    final cmp = duration['same_rounds_comparison'] as Map<String, dynamic>;
    final hm = cmp['historical_median'] as Map<String, dynamic>;
    final fb = cmp['feature_based'] as Map<String, dynamic>;

    return SectionCard(
      title: duration['label'] as String,
      subtitle: duration['note'] as String,
      children: [
        if (status != 'ok') Text(status, style: const TextStyle(fontWeight: FontWeight.w700)),
        LabeledValue('Historical median — mean absolute error', '${hist['mean_absolute_error_seconds'] ?? '—'} s (n=${hist['n']})'),
        LabeledValue('Actual inside middle 50%', percent(hist['inside_middle_50_rate'] as num?)),
        const Divider(),
        Text('Same rounds (n=${cmp['n']}) — ${cmp['status'] == 'ok' ? 'comparison' : cmp['status']}', style: const TextStyle(fontWeight: FontWeight.w600)),
        LabeledValue('Historical median MAE', '${hm['mean_absolute_error_seconds'] ?? '—'} s · in range ${percent(hm['inside_middle_50_rate'] as num?)}'),
        LabeledValue('Feature-based MAE', '${fb['mean_absolute_error_seconds'] ?? '—'} s · in range ${percent(fb['inside_middle_50_rate'] as num?)}'),
        Text(fb['feature'] as String, style: Theme.of(context).textTheme.bodySmall),
      ],
    );
  }
}

class _EventTimingCard extends StatelessWidget {
  const _EventTimingCard({required this.timing});

  final Map<String, dynamic> timing;

  @override
  Widget build(BuildContext context) {
    final cmp = timing['same_events_comparison'] as Map<String, dynamic>;

    return SectionCard(
      title: timing['label'] as String,
      subtitle: '${timing['definition']}\n${timing['baseline_definition']}',
      children: [
        LabeledValue('Forecasts', '${timing['forecasts']} (scored ${timing['scored']}, pending ${timing['pending']}, unscored ${timing['unscored']})'),
        LabeledValue('Extrapolation MAE (all scored)', '${timing['extrapolation_mae_seconds'] ?? '—'} s'),
        const Divider(),
        Text('Same events (n=${cmp['n']})${timing['status'] == 'ok' ? '' : ' — ${timing['status']}'}', style: const TextStyle(fontWeight: FontWeight.w600)),
        LabeledValue('Extrapolation MAE', '${cmp['extrapolation_mae_seconds'] ?? '—'} s'),
        LabeledValue('Median-interval baseline MAE', '${cmp['median_interval_baseline_mae_seconds'] ?? '—'} s'),
      ],
    );
  }
}

class _RangeCard extends StatelessWidget {
  const _RangeCard({required this.range});

  final Map<String, dynamic> range;

  @override
  Widget build(BuildContext context) {
    final models = range['models'] as Map<String, dynamic>;
    final base = models['baseline'] as Map<String, dynamic>;
    final feat = models['feature_model'] as Map<String, dynamic>;
    final seventy = range['seventy_percent_check'] as Map<String, dynamic>;

    String calibration(Map<String, dynamic>? bin) => bin == null ? 'no forecasts near 70%' : '${percent(bin['actual_success_rate'] as num)} succeeded of ${bin['n']} (mean confidence ${percent(bin['mean_confidence'] as num)})';

    return SectionCard(
      title: range['label'] as String,
      subtitle: '${range['baseline_description']}\n${range['feature_description']}',
      children: [
        if (range['status'] != 'ok') Text('${range['status']} (n=${range['n']})', style: const TextStyle(fontWeight: FontWeight.w700)),
        LabeledValue('Scored rounds', '${range['n']}'),
        LabeledValue('Accuracy — most-frequent baseline', percent(base['accuracy'] as num?)),
        LabeledValue('Accuracy — feature model', percent(feat['accuracy'] as num?)),
        LabeledValue('Brier score (lower is better)', '${base['brier_score'] ?? '—'} vs ${feat['brier_score'] ?? '—'}'),
        LabeledValue('FAR forecasts correct (feature model)', '${feat['far_correct']} / ${feat['far_predicted']} (${percent(feat['far_precision'] as num?)})'),
        LabeledValue('FAR forecasts correct (baseline)', '${base['far_correct']} / ${base['far_predicted']}'),
        LabeledValue('~70% confidence — feature model', calibration(seventy['feature_model'] as Map<String, dynamic>?)),
        LabeledValue('~70% confidence — baseline', calibration(seventy['baseline'] as Map<String, dynamic>?)),
        const SizedBox(height: 6),
        const Text('Calibration (feature model)', style: TextStyle(fontWeight: FontWeight.w600)),
        for (final bin in (feat['calibration'] as List).cast<Map<String, dynamic>>())
          LabeledValue('Confidence ${bin['range']}', '${percent(bin['actual_success_rate'] as num)} of ${bin['n']}'),
      ],
    );
  }
}

class _SimulationCard extends StatelessWidget {
  const _SimulationCard({required this.simulation});

  final Map<String, dynamic>? simulation;

  @override
  Widget build(BuildContext context) {
    final sim = simulation;
    if (sim == null) {
      return const SectionCard(title: 'Paper simulation', children: [Text('Insufficient data.')]);
    }
    final rules = sim['rules'] as Map<String, dynamic>;
    final scenarios = sim['scenarios'] as Map<String, dynamic>;

    Widget scenario(String title, Map<String, dynamic> s) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
          LabeledValue('Completed all ${rules['steps']} steps', '${s['completed_all_steps']}'),
          LabeledValue('Lost the full balance', '${s['lost_full_balance']}'),
          LabeledValue('Mean ending balance', '${s['mean_ending_balance'] ?? '—'} units'),
          for (final d in (s['ending_balance_distribution'] as List).cast<Map<String, dynamic>>()) LabeledValue('Ended with ${d['ending_balance']}', '${d['windows']} windows'),
        ]);

    return SectionCard(
      title: sim['label'] as String,
      subtitle: 'Start ${rules['starting_balance']} units · ${rules['stake']} · cash out ${rules['cashout_multiplier']}x · ${rules['rounding']} · ${rules['skip_rule']}',
      children: [
        LabeledValue('Eligible fully observed windows', '${sim['eligible_windows']}'),
        scenario('If exactly ${rules['cashout_multiplier']}x counts as a win', scenarios['exact_counts_as_win'] as Map<String, dynamic>),
        const Divider(),
        scenario('If exactly ${rules['cashout_multiplier']}x counts as a loss', scenarios['exact_counts_as_loss'] as Map<String, dynamic>),
      ],
    );
  }
}
