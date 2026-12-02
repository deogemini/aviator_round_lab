import 'package:flutter/material.dart';

import '../api.dart';
import '../format.dart';
import '../widgets.dart';

/// Paste the multipliers from a game's history strip to test the rules on real results.
class ImportScreen extends StatefulWidget {
  const ImportScreen({super.key, this.initialLabel = 'SportPesa Aviator'});

  final String initialLabel;

  @override
  State<ImportScreen> createState() => _ImportScreenState();
}

class _ImportScreenState extends State<ImportScreen> {
  late final TextEditingController _label = TextEditingController(text: widget.initialLabel);
  final _text = TextEditingController();
  bool _newestFirst = true;
  bool _continues = false;
  bool _busy = false;
  String? _error;
  Map<String, dynamic>? _result;

  static final _number = RegExp(r'^\d{1,7}(\.\d{1,2})?$');

  @override
  void initState() {
    super.initState();
    _text.addListener(() => setState(() {}));
  }

  @override
  void dispose() {
    _label.dispose();
    _text.dispose();
    super.dispose();
  }

  /// Local preview using the same rules as the server (which validates again).
  ({List<double> values, List<String> invalid}) _preview() {
    final tokens = _text.text.replaceAll(RegExp('[xX]'), ' ').split(RegExp(r'[\s,;|]+')).where((t) => t.isNotEmpty);
    final values = <double>[];
    final invalid = <String>[];
    for (final token in tokens) {
      final value = double.tryParse(token);
      if (_number.hasMatch(token) && value != null && value >= 1.0) {
        values.add(value);
      } else {
        invalid.add(token);
      }
    }
    return (values: values, invalid: invalid);
  }

  Future<void> _submit() async {
    final lab = LabScope.of(context);
    setState(() {
      _busy = true;
      _error = null;
      _result = null;
    });

    try {
      final result = await lab.importRounds(label: _label.text.trim(), text: _text.text, newestFirst: _newestFirst, continuesPrevious: _continues);
      setState(() {
        _result = result;
        _text.clear();
      });
    } on ApiException catch (e) {
      setState(() => _error = e.fieldErrors.values.firstOrNull ?? e.message);
    } finally {
      if (mounted) {
        setState(() => _busy = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final preview = _preview();
    final colours = {
      'blue': preview.values.where((v) => v < 2).length,
      'purple': preview.values.where((v) => v >= 2 && v < 10).length,
      'pink': preview.values.where((v) => v >= 10).length,
    };
    final canSubmit = !_busy && preview.values.isNotEmpty && preview.invalid.isEmpty && _label.text.trim().length >= 2;

    return Scaffold(
      appBar: AppBar(title: const Text('Import round history')),
      body: ListView(padding: const EdgeInsets.only(bottom: 32), children: [
        const SectionCard(
          title: 'How it works',
          children: [
            Text('Paste the multipliers shown in the game\'s history strip, e.g. "9.72x 1.89x 1.40x". '
                'The lab tests every order-based rule against its baseline on them.'),
            SizedBox(height: 6),
            Text('The strip has no round times, so clock-minute rules, flight duration and the 7x timing experiment '
                'are not applicable to imported history. Paste again later: rounds already imported are skipped.'),
          ],
        ),
        SectionCard(title: 'Results to import', children: [
          TextField(
            key: const Key('import-label'),
            controller: _label,
            decoration: const InputDecoration(labelText: 'Name for this history', helperText: 'Pastes with the same name are joined together'),
          ),
          const SizedBox(height: 12),
          TextField(
            key: const Key('import-text'),
            controller: _text,
            minLines: 4,
            maxLines: 10,
            keyboardType: TextInputType.multiline,
            decoration: const InputDecoration(labelText: 'Multipliers', hintText: '9.72x 1.89x 1.40x 1.01x 1.00x …', border: OutlineInputBorder()),
          ),
          const SizedBox(height: 8),
          SegmentedButton<bool>(
            showSelectedIcon: false,
            segments: const [
              ButtonSegment(value: true, label: Text('Newest first (as in game)')),
              ButtonSegment(value: false, label: Text('Oldest first')),
            ],
            selected: {_newestFirst},
            onSelectionChanged: (s) => setState(() => _newestFirst = s.first),
          ),
          CheckboxListTile(
            contentPadding: EdgeInsets.zero,
            value: _continues,
            onChanged: (v) => setState(() => _continues = v ?? false),
            title: const Text('These rounds follow straight on from my last import'),
            subtitle: const Text('Leave off unless you are sure no rounds were missed in between. Overlapping rounds are detected automatically.'),
          ),
          if (preview.values.isNotEmpty)
            Text('${preview.values.length} rounds: ${colours['blue']} blue · ${colours['purple']} purple · ${colours['pink']} pink'),
          if (preview.invalid.isNotEmpty)
            Text('Not multipliers: ${preview.invalid.take(5).join(', ')}', style: TextStyle(color: Theme.of(context).colorScheme.error)),
          if (_error != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_error!, style: TextStyle(color: Theme.of(context).colorScheme.error))),
          const SizedBox(height: 12),
          FilledButton.icon(
            key: const Key('import-submit'),
            onPressed: canSubmit ? _submit : null,
            icon: _busy ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.upload),
            label: Text(_busy ? 'Importing…' : 'Import ${preview.values.length} rounds'),
          ),
        ]),
        if (_result != null)
          SectionCard(title: 'Imported', children: [
            LabeledValue('New rounds added', '${_result!['added']}'),
            LabeledValue('Already imported (skipped)', '${_result!['overlap_skipped']}'),
            LabeledValue('Total rounds in "${_result!['room_label']}"', '${_result!['total_rounds']}'),
            if (_result!['gap_before'] == true)
              const Text('These did not connect to your previous paste, so a gap was recorded and no rule is scored across it.'),
            const SizedBox(height: 8),
            Text('Open Results to see each rule against its baseline. Comparisons need at least 30 scored forecasts; '
                'a few hundred rounds give a real answer.', style: TextStyle(color: stateColour('pending'))),
          ]),
      ]),
    );
  }
}
