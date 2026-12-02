import 'package:flutter/material.dart';

import 'controller.dart';
import 'format.dart';

class LabScope extends InheritedNotifier<LabController> {
  const LabScope({super.key, required LabController controller, required super.child}) : super(notifier: controller);

  static LabController of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<LabScope>()!.notifier!;
}

/// Multiplier and colour name together, e.g. "12.40x Pink".
class MultiplierChip extends StatelessWidget {
  const MultiplierChip({super.key, required this.multiplier, required this.colour, this.large = false});

  final String? multiplier;
  final String? colour;
  final bool large;

  @override
  Widget build(BuildContext context) {
    final c = colourFor(colour);
    final name = colour == null ? '' : '${colour![0].toUpperCase()}${colour!.substring(1)}';

    return Container(
      padding: EdgeInsets.symmetric(horizontal: large ? 14 : 8, vertical: large ? 8 : 3),
      decoration: BoxDecoration(color: c.withValues(alpha: 0.15), borderRadius: BorderRadius.circular(20), border: Border.all(color: c)),
      child: Text(
        multiplier == null ? '—' : '${multiplier}x  $name',
        style: TextStyle(color: c, fontWeight: FontWeight.w700, fontSize: large ? 22 : 13),
      ),
    );
  }
}

class StateChip extends StatelessWidget {
  const StateChip(this.state, {super.key});

  final String state;

  @override
  Widget build(BuildContext context) {
    final c = stateColour(state);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(color: c.withValues(alpha: 0.15), borderRadius: BorderRadius.circular(6)),
      child: Text(stateLabel(state), style: TextStyle(color: c, fontWeight: FontWeight.w600, fontSize: 12)),
    );
  }
}

class SectionCard extends StatelessWidget {
  const SectionCard({super.key, required this.title, required this.children, this.subtitle, this.trailing});

  final String title;
  final String? subtitle;
  final Widget? trailing;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.fromLTRB(12, 6, 12, 6),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Wrap(
              spacing: 8,
              runSpacing: 6,
              crossAxisAlignment: WrapCrossAlignment.center,
              alignment: WrapAlignment.spaceBetween,
              children: [
                Text(title, style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
                ?trailing,
              ],
            ),
            if (subtitle != null) ...[
              const SizedBox(height: 2),
              Text(subtitle!, style: theme.textTheme.bodySmall),
            ],
            const SizedBox(height: 8),
            ...children,
          ],
        ),
      ),
    );
  }
}

class LabeledValue extends StatelessWidget {
  const LabeledValue(this.label, this.value, {super.key, this.emphasis = false});

  final String label;
  final String value;
  final bool emphasis;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(flex: 5, child: Text(label, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: Theme.of(context).hintColor))),
          Expanded(
            flex: 6,
            child: Text(value, textAlign: TextAlign.right, style: TextStyle(fontWeight: emphasis ? FontWeight.w700 : FontWeight.w500, fontSize: emphasis ? 16 : 14)),
          ),
        ],
      ),
    );
  }
}

class ErrorBanner extends StatelessWidget {
  const ErrorBanner(this.message, {super.key, this.onRetry});

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return MaterialBanner(
      content: Text(message),
      leading: const Icon(Icons.cloud_off),
      actions: [TextButton(onPressed: onRetry, child: const Text('Retry'))],
    );
  }
}

class NeedsRoom extends StatelessWidget {
  const NeedsRoom({super.key});

  @override
  Widget build(BuildContext context) {
    return const Center(
      child: Padding(
        padding: EdgeInsets.all(24),
        child: Text('Choose a platform and room on the Platforms tab first.', textAlign: TextAlign.center),
      ),
    );
  }
}
