import 'package:flutter/material.dart';

import '../api.dart';
import '../controller.dart';
import '../format.dart';
import '../models.dart';
import '../widgets.dart';

class HistoryScreen extends StatefulWidget {
  const HistoryScreen({super.key});

  @override
  State<HistoryScreen> createState() => _HistoryScreenState();
}

class _HistoryScreenState extends State<HistoryScreen> {
  String? _colour;
  final _min = TextEditingController();
  final _max = TextEditingController();
  DateTime? _date;
  List<RoundInfo> _rounds = [];
  String? _error;
  int? _loadedFor;

  @override
  void dispose() {
    _min.dispose();
    _max.dispose();
    super.dispose();
  }

  Future<void> _load(LabController lab) async {
    final room = lab.selectedRoom;
    if (room == null) {
      return;
    }
    final query = <String, String>{
      'per_page': '100',
      'colour': ?_colour,
      if (_min.text.trim().isNotEmpty) 'min_multiplier': _min.text.trim(),
      if (_max.text.trim().isNotEmpty) 'max_multiplier': _max.text.trim(),
    };

    if (_date != null) {
      final local = lab.fmt.local(DateTime.utc(_date!.year, _date!.month, _date!.day));
      final offset = local.timeZoneOffset;
      final start = DateTime.utc(_date!.year, _date!.month, _date!.day).subtract(offset);
      query['from'] = start.toIso8601String();
      query['to'] = start.add(const Duration(days: 1)).toIso8601String();
    }

    try {
      final response = (await lab.api.get('streams/${room.streamId}/rounds', query)) as Map<String, dynamic>;
      _rounds = (response['data'] as List).map((r) => RoundInfo(r as Map<String, dynamic>)).toList();
      _error = null;
    } on ApiException catch (e) {
      _error = e.message;
    }
    _loadedFor = room.streamId;
    if (mounted) {
      setState(() {});
    }
  }

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    if (lab.selectedRoom == null) {
      return const NeedsRoom();
    }
    if (_loadedFor != lab.selectedRoom!.streamId) {
      _loadedFor = lab.selectedRoom!.streamId;
      WidgetsBinding.instance.addPostFrameCallback((_) => _load(lab));
    }

    return Column(children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(10, 8, 10, 0),
        child: Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
          DropdownButton<String?>(
            value: _colour,
            hint: const Text('Any colour'),
            items: const [
              DropdownMenuItem(value: null, child: Text('Any colour')),
              DropdownMenuItem(value: 'blue', child: Text('Blue 1.00–1.99x')),
              DropdownMenuItem(value: 'purple', child: Text('Purple 2.00–9.99x')),
              DropdownMenuItem(value: 'pink', child: Text('Pink 10.00x+')),
            ],
            onChanged: (v) => setState(() => _colour = v),
          ),
          SizedBox(width: 80, child: TextField(controller: _min, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'Min x'))),
          SizedBox(width: 80, child: TextField(controller: _max, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'Max x'))),
          TextButton.icon(
            icon: const Icon(Icons.calendar_today, size: 16),
            label: Text(_date == null ? 'Any date' : '${_date!.year}-${_date!.month.toString().padLeft(2, '0')}-${_date!.day.toString().padLeft(2, '0')}'),
            onPressed: () async {
              final picked = await showDatePicker(context: context, firstDate: DateTime(2020), lastDate: DateTime(2100), initialDate: _date ?? DateTime.now());
              setState(() => _date = picked);
            },
          ),
          if (_date != null) IconButton(icon: const Icon(Icons.clear), onPressed: () => setState(() => _date = null)),
          FilledButton(onPressed: () => _load(lab), child: const Text('Apply')),
        ]),
      ),
      if (_error != null) ErrorBanner(_error!, onRetry: () => _load(lab)),
      Expanded(
        child: RefreshIndicator(
          onRefresh: () => _load(lab),
          child: ListView.separated(
            itemCount: _rounds.length,
            separatorBuilder: (_, _) => const Divider(height: 1),
            itemBuilder: (context, i) {
              final r = _rounds[i];
              return ListTile(
                dense: true,
                leading: MultiplierChip(multiplier: r.finalMultiplier, colour: r.colour),
                title: Text(r.roundId),
                subtitle: Text(r.timeEstimated
                    ? 'Round #${r.sequence ?? '?'} in order · time not recorded'
                    : 'Ended ${lab.fmt.dateTime(r.endedAt)} · ${r.durationMs == null ? 'duration unavailable' : 'flight ${seconds(r.durationMs, digits: 2)}'}'),
              );
            },
          ),
        ),
      ),
    ]);
  }
}
