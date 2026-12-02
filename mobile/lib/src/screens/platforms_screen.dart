import 'package:flutter/material.dart';

import '../api.dart';
import '../models.dart';
import '../widgets.dart';
import 'import_screen.dart';

class PlatformsScreen extends StatelessWidget {
  const PlatformsScreen({super.key, required this.onRoomSelected});

  final VoidCallback onRoomSelected;

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);

    return RefreshIndicator(
      onRefresh: lab.loadPlatforms,
      child: ListView(
        padding: const EdgeInsets.only(bottom: 24),
        children: [
          if (lab.error != null) ErrorBanner(lab.error!, onRetry: lab.loadPlatforms),
          const Padding(
            padding: EdgeInsets.fromLTRB(16, 16, 16, 4),
            child: Text('Choose a data source. Demo data is simulated and never shown as live. '
                'This app is read-only: it never places bets.'),
          ),
          if (lab.loading && lab.platforms.isEmpty) const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator())),
          for (final platform in lab.platforms) _PlatformCard(platform: platform, onRoomSelected: onRoomSelected),
        ],
      ),
    );
  }
}

class _PlatformCard extends StatelessWidget {
  const _PlatformCard({required this.platform, required this.onRoomSelected});

  final PlatformInfo platform;
  final VoidCallback onRoomSelected;

  @override
  Widget build(BuildContext context) {
    final lab = LabScope.of(context);
    final unavailable = !platform.available;

    return SectionCard(
      title: platform.name,
      subtitle: switch (platform.mode) {
        'demo' => 'Seeded demo generator',
        'shared_feed' => 'Shared operator feed — select a room, no sign-in needed',
        'account_linked' => 'Account-linked feed — sign in on the operator page',
        'import' => 'Results you pasted from a game\'s history strip, and CSV replays',
        _ => null,
      },
      trailing: Chip(
        label: Text(platform.availabilityLabel),
        backgroundColor: unavailable ? Colors.grey.withValues(alpha: 0.2) : Colors.green.withValues(alpha: 0.15),
      ),
      children: [
        if (unavailable)
          Text(platform.unavailableReason ?? 'Integration unavailable.', style: TextStyle(color: Theme.of(context).hintColor))
        else ...[
          if (platform.mode == 'import') ...[
            if (lab.isAdmin)
              OutlinedButton.icon(
                key: const Key('open-import'),
                icon: const Icon(Icons.content_paste),
                label: const Text('Import round history'),
                onPressed: () async {
                  await Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ImportScreen()));
                  if (lab.selectedRoom != null && lab.selectedPlatformKey == 'import') {
                    onRoomSelected();
                  }
                },
              )
            else
              const Text('Only the lab administrator can import history.'),
            if (platform.rooms.isEmpty) const Text('Nothing imported yet.'),
          ],
          if (platform.mode == 'account_linked') ...[
            Text('Connection: ${platform.connectionStatus ?? 'not connected'} (authorization alone does not make the feed live)'),
            const SizedBox(height: 6),
            if (!lab.isAdmin) const Text('Only the lab administrator can connect the operator account.'),
            if (lab.isAdmin) OutlinedButton.icon(
              icon: const Icon(Icons.open_in_browser),
              label: const Text('Sign in with operator'),
              onPressed: () async {
                final messenger = ScaffoldMessenger.of(context);
                try {
                  final message = await lab.connectPlatform(platform);
                  messenger.showSnackBar(SnackBar(content: Text(message)));
                } on ApiException catch (e) {
                  messenger.showSnackBar(SnackBar(content: Text(e.message)));
                }
              },
            ),
          ],
          if (platform.rooms.isEmpty && platform.mode != 'import') const Text('No rooms yet. Rooms appear when the feed sends events.'),
          for (final room in platform.rooms)
            ListTile(
              contentPadding: EdgeInsets.zero,
              leading: Icon(lab.selectedRoom?.streamId == room.streamId ? Icons.radio_button_checked : Icons.radio_button_off),
              title: Text(room.roomLabel),
              subtitle: Text(room.orderOnly ? 'imported · round order only · stream #${room.streamId}' : '${room.source} data · stream #${room.streamId}'),
              onTap: () async {
                await lab.selectRoom(platform, room);
                onRoomSelected();
              },
            ),
        ],
      ],
    );
  }
}
