import 'dart:convert';

import 'package:flutter/material.dart';

import '../api.dart';
import '../controller.dart';
import '../widgets.dart';

class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  late final TextEditingController _server;
  late final TextEditingController _lookback;
  Future<dynamic>? _rules;

  @override
  void initState() {
    super.initState();
    _server = TextEditingController();
    _lookback = TextEditingController();
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final lab = LabScope.of(context);
    if (_server.text.isEmpty) {
      _server.text = lab.serverAddress;
      _lookback.text = '${lab.settings?['lookback_rounds'] ?? ''}';
    }
    _rules ??= lab.api.get('rules');
  }

  @override
  void dispose() {
    _server.dispose();
    _lookback.dispose();
    super.dispose();
  }

  void _toast(String message) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);
    final zones = ((lab.settings?['available_timezones'] as List?) ?? ['Africa/Dar_es_Salaam']).cast<String>();

    final admin = lab.isAdmin;
    const adminOnly = 'Only the lab administrator can change this.';

    return ListView(padding: const EdgeInsets.only(bottom: 32), children: [
      SectionCard(
        title: 'Account',
        trailing: Chip(label: Text(admin ? 'Administrator' : 'Member')),
        children: [
          LabeledValue('Name', lab.user?.name ?? '—'),
          LabeledValue('Email', lab.user?.email ?? '—'),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            icon: const Icon(Icons.logout),
            label: const Text('Sign out'),
            onPressed: () async {
              final confirmed = await showDialog<bool>(
                context: context,
                builder: (context) => AlertDialog(
                  title: const Text('Sign out?'),
                  content: const Text('You will need your email and password to sign in again.'),
                  actions: [
                    TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')),
                    FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Sign out')),
                  ],
                ),
              );
              if (confirmed == true) {
                await lab.logout();
              }
            },
          ),
        ],
      ),
      SectionCard(title: 'Server', subtitle: 'Android emulator: http://10.0.2.2:8000 · physical phone: your computer\'s LAN IP', children: [
        TextField(controller: _server, decoration: const InputDecoration(labelText: 'Server address')),
        const SizedBox(height: 8),
        FilledButton(
          onPressed: () async {
            await lab.setServerAddress(_server.text);
            _toast(lab.error ?? 'Connected');
            setState(() => _rules = lab.api.get('rules'));
          },
          child: const Text('Save and reconnect'),
        ),
      ]),
      SectionCard(title: 'Display', subtitle: admin ? null : adminOnly, children: [
        DropdownButtonFormField<String>(
          isExpanded: true,
          initialValue: zones.contains(lab.timezone) ? lab.timezone : zones.first,
          decoration: const InputDecoration(labelText: 'Timezone for displayed times'),
          items: [for (final z in zones) DropdownMenuItem(value: z, child: Text(z))],
          onChanged: !admin
              ? null
              : (zone) async {
                  if (zone != null) {
                    await lab.updateSettings({'display_timezone': zone});
                  }
                },
        ),
        const SizedBox(height: 8),
        TextField(controller: _lookback, enabled: admin, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'Lookback (rounds) for estimates and observations')),
        const SizedBox(height: 8),
        OutlinedButton(
          onPressed: !admin ? null : () async {
            try {
              await lab.updateSettings({'lookback_rounds': int.tryParse(_lookback.text) ?? 0});
              _toast('Saved');
            } on ApiException catch (e) {
              _toast(e.message);
            }
          },
          child: const Text('Save lookback'),
        ),
      ]),
      _ObservationsCard(lab: lab),
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
        child: Text('Experiment parameters', style: Theme.of(context).textTheme.titleLarge),
      ),
      Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16),
        child: Text('Parameters are frozen per version. Saving creates a new version from now on; earlier forecasts keep their original version, target and window.'
            '${admin ? '' : ' $adminOnly'}'),
      ),
      FutureBuilder<dynamic>(
        future: _rules,
        builder: (context, snapshot) {
          if (!snapshot.hasData) {
            return Padding(padding: const EdgeInsets.all(24), child: Center(child: snapshot.hasError ? Text(snapshot.error.toString()) : const CircularProgressIndicator()));
          }
          final rules = ((snapshot.data as Map)['data'] as List).cast<Map<String, dynamic>>();
          return Column(children: [
            for (final rule in rules)
              _RuleEditor(
                rule: rule,
                editable: admin,
                onSaved: () => setState(() => _rules = lab.api.get('rules')),
              ),
          ]);
        },
      ),
    ]);
  }
}

class _ObservationsCard extends StatefulWidget {
  const _ObservationsCard({required this.lab});

  final LabController lab;

  @override
  State<_ObservationsCard> createState() => _ObservationsCardState();
}

class _ObservationsCardState extends State<_ObservationsCard> {
  Future<dynamic>? _future;
  int? _streamId;

  @override
  Widget build(BuildContext context) {
    final lab = widget.lab;
    if (lab.selectedRoom == null) {
      return const SizedBox.shrink();
    }
    if (_streamId != lab.selectedRoom!.streamId) {
      _streamId = lab.selectedRoom!.streamId;
      _future = lab.api.get('streams/$_streamId/observations');
    }
    return FutureBuilder<dynamic>(
      future: _future,
      builder: (context, snapshot) {
        if (!snapshot.hasData) {
          return const SizedBox.shrink();
        }
        final obs = snapshot.data as Map<String, dynamic>;
        final counts = obs['colour_counts'] as Map<String, dynamic>;
        return SectionCard(
          title: 'Rule D observations (last ${obs['rounds_observed']} rounds)',
          subtitle: obs['note'] as String,
          children: [
            for (final c in ['blue', 'purple', 'pink'])
              LabeledValue(c[0].toUpperCase() + c.substring(1), '${(counts[c] as Map)['count']} (${(((counts[c] as Map)['proportion'] ?? 0) * 100).toStringAsFixed(1)}%)'),
            LabeledValue('Current purple run', '${obs['current_purple_run']}'),
            LabeledValue('Current blue run', '${obs['current_blue_run']}'),
            LabeledValue('Purple run lengths', jsonEncode((obs['purple_runs'] as Map)['length_distribution'])),
            LabeledValue('3–5 blues ending in one minute', jsonEncode(obs['blue_streaks_within_one_minute'])),
            LabeledValue('Exact 1.00x run lengths', jsonEncode(obs['exact_1x_runs_length_distribution'])),
          ],
        );
      },
    );
  }
}

class _RuleEditor extends StatefulWidget {
  const _RuleEditor({required this.rule, required this.onSaved, required this.editable});

  final Map<String, dynamic> rule;
  final VoidCallback onSaved;
  final bool editable;

  @override
  State<_RuleEditor> createState() => _RuleEditorState();
}

class _RuleEditorState extends State<_RuleEditor> {
  late Map<String, TextEditingController> _fields;
  late bool _enabled;
  final _notes = TextEditingController();

  @override
  void initState() {
    super.initState();
    final params = (widget.rule['params'] as Map).cast<String, dynamic>();
    _fields = {for (final e in params.entries) e.key: TextEditingController(text: jsonEncode(e.value))};
    _enabled = widget.rule['enabled'] as bool;
  }

  @override
  void dispose() {
    for (final c in _fields.values) {
      c.dispose();
    }
    _notes.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);
    final rule = widget.rule;

    return Card(
      margin: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      child: ExpansionTile(
        title: Text('${rule['title']}'),
        subtitle: Text('v${rule['version']} · ${rule['enabled'] == true ? 'enabled' : 'disabled'}${rule['disabled_reason'] != null ? ' — ${rule['disabled_reason']}' : ''}'),
        childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
        children: [
          for (final e in _fields.entries)
            Padding(
              padding: const EdgeInsets.only(bottom: 6),
              child: TextField(controller: e.value, enabled: widget.editable, decoration: InputDecoration(labelText: e.key, helperText: 'JSON value, e.g. 5, "20.00", ["1.43","1.13"] or null')),
            ),
          SwitchListTile(contentPadding: EdgeInsets.zero, title: const Text('Enabled'), value: _enabled, onChanged: widget.editable ? (v) => setState(() => _enabled = v) : null),
          if (widget.editable) ...[
            TextField(controller: _notes, decoration: const InputDecoration(labelText: 'Why this version? (notes)')),
            const SizedBox(height: 8),
          ],
          if (widget.editable) FilledButton(
            onPressed: () async {
              final messenger = ScaffoldMessenger.of(context);
              final params = <String, dynamic>{};
              for (final e in _fields.entries) {
                try {
                  params[e.key] = jsonDecode(e.value.text);
                } catch (_) {
                  params[e.key] = e.value.text;
                }
              }
              try {
                await lab.api.post('rules/${rule['code']}/versions', {'params': params, 'enabled': _enabled, 'notes': _notes.text});
                messenger.showSnackBar(const SnackBar(content: Text('Saved as a new frozen version')));
                widget.onSaved();
              } on ApiException catch (e) {
                messenger.showSnackBar(SnackBar(content: Text(e.message)));
              }
            },
            child: const Text('Save as new version'),
          ),
        ],
      ),
    );
  }
}
