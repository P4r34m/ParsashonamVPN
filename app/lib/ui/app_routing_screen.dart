import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../l10n/strings.dart';
import '../services/app_routing.dart';

class AppRoutingScreen extends StatefulWidget {
  const AppRoutingScreen({super.key});
  @override
  State<AppRoutingScreen> createState() => _AppRoutingScreenState();
}

class _AppRoutingScreenState extends State<AppRoutingScreen> {
  AppRouting? draft;
  List<RoutingApp>? apps;
  bool loadingApps = false;
  bool readFailed = false;
  bool listFailed = false;
  bool saving = false;
  String search = '';

  @override
  void initState() {
    super.initState();
    _read();
  }

  Future<void> _read() async {
    setState(() => readFailed = false);
    try {
      final rules = await AppRouting.read();
      if (!mounted) return;
      setState(() => draft = rules);
      if (rules.mode != RoutingMode.off) await _apps();
    } catch (_) {
      if (mounted) setState(() => readFailed = true);
    }
  }

  Future<void> _apps() async {
    if (apps != null || loadingApps) return;
    setState(() {
      loadingApps = true;
      listFailed = false;
    });
    try {
      final rows = await AppRouting.apps();
      if (mounted) setState(() => apps = rows);
    } catch (_) {
      if (mounted) setState(() => listFailed = true);
    } finally {
      if (mounted) setState(() => loadingApps = false);
    }
  }

  Future<void> _save() async {
    setState(() => saving = true);
    final t = S.of(context);
    try {
      await draft!.save();
      if (mounted) Navigator.pop(context, true);
    } catch (error) {
      if (mounted) {
        final missing =
            error is PlatformException && error.code == 'NO_SELECTED_APPS';
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(missing ? t.routingNeedApp : t.preferenceSaveError),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = S.of(context);
    final rules = draft;
    if (rules == null) {
      return Scaffold(
        appBar: AppBar(title: Text(t.routingTitle)),
        body: Center(
          child: readFailed
              ? TextButton(onPressed: _read, child: Text(t.retry))
              : const CircularProgressIndicator(),
        ),
      );
    }
    final enabled = rules.mode != RoutingMode.off;
    final installed = apps ?? const <RoutingApp>[];
    final known = {for (final app in installed) app.package};
    final rows =
        [
              ...installed,
              // Keep stale entries removable when a selected application disappears.
              if (apps != null)
                for (final pkg in rules.selected.difference(known))
                  RoutingApp(pkg, pkg, null),
            ]
            .where(
              (app) =>
                  app.label.toLowerCase().contains(search) ||
                  app.package.toLowerCase().contains(search),
            )
            .toList();
    final valid =
        !enabled || (apps != null && rules.selected.any(known.contains));
    return Scaffold(
      appBar: AppBar(
        title: Text(t.routingTitle),
        actions: [
          TextButton(
            onPressed: valid && !saving ? _save : null,
            child: Text(t.routingSave),
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.all(12),
              child: SegmentedButton<RoutingMode>(
                showSelectedIcon: false,
                segments: [
                  ButtonSegment(
                    value: RoutingMode.off,
                    label: Text(t.routingOff),
                  ),
                  const ButtonSegment(
                    value: RoutingMode.bypass,
                    label: Text('Bypass'),
                  ),
                  const ButtonSegment(
                    value: RoutingMode.only,
                    label: Text('OnlyApp'),
                  ),
                ],
                selected: {rules.mode},
                onSelectionChanged: saving
                    ? null
                    : (choice) {
                        setState(() {
                          rules.mode = choice.single;
                          if (rules.mode == RoutingMode.off) search = '';
                        });
                        if (rules.mode != RoutingMode.off) _apps();
                      },
              ),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Text(switch (rules.mode) {
                RoutingMode.off => t.routingOffHint,
                RoutingMode.bypass => t.routingBypassHint,
                RoutingMode.only => t.routingOnlyHint,
              }),
            ),
            if (enabled) ...[
              Padding(
                padding: const EdgeInsets.all(12),
                child: TextField(
                  enabled: !saving,
                  decoration: InputDecoration(
                    prefixIcon: const Icon(Icons.search),
                    hintText: t.routingSearch,
                  ),
                  onChanged: (value) =>
                      setState(() => search = value.trim().toLowerCase()),
                ),
              ),
              Expanded(
                child: loadingApps
                    ? const Center(child: CircularProgressIndicator())
                    : listFailed
                    ? Center(
                        child: TextButton(
                          onPressed: _apps,
                          child: Text(t.retry),
                        ),
                      )
                    : rows.isEmpty
                    ? Center(child: Text(t.routingEmpty))
                    : ListView.builder(
                        itemCount: rows.length,
                        itemBuilder: (_, index) {
                          final app = rows[index];
                          return CheckboxListTile(
                            value: rules.selected.contains(app.package),
                            secondary: app.icon == null
                                ? const Icon(Icons.apps)
                                : Image.memory(
                                    app.icon!,
                                    width: 32,
                                    height: 32,
                                  ),
                            title: Text(app.label),
                            subtitle: Text(
                              known.contains(app.package)
                                  ? app.package
                                  : t.routingMissing,
                            ),
                            onChanged: saving
                                ? null
                                : (value) => setState(() {
                                    if (value == true) {
                                      rules.selected.add(app.package);
                                    } else {
                                      rules.selected.remove(app.package);
                                    }
                                  }),
                          );
                        },
                      ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
