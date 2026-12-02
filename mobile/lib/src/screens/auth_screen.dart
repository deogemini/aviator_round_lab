import 'package:flutter/material.dart';

import '../api.dart';
import '../widgets.dart';

/// Sign in or create a lab account. The first account on a new server becomes the administrator.
class AuthScreen extends StatefulWidget {
  const AuthScreen({super.key});

  @override
  State<AuthScreen> createState() => _AuthScreenState();
}

class _AuthScreenState extends State<AuthScreen> {
  final _form = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  final _server = TextEditingController();
  bool _registering = false;
  bool _busy = false;
  bool _showPassword = false;
  bool _showServer = false;
  String? _error;
  Map<String, String> _fieldErrors = {};

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_server.text.isEmpty) {
      _server.text = LabScope.of(context).serverAddress;
    }
  }

  @override
  void dispose() {
    for (final c in [_name, _email, _password, _confirm, _server]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _error = null;
      _fieldErrors = {};
    });

    if (!_form.currentState!.validate()) {
      return;
    }

    final lab = LabScope.of(context);
    setState(() => _busy = true);

    try {
      if (_server.text.trim() != lab.serverAddress) {
        await lab.setServerAddress(_server.text);
      }

      if (_registering) {
        await lab.register(_name.text.trim(), _email.text.trim(), _password.text, _confirm.text);
      } else {
        await lab.login(_email.text.trim(), _password.text);
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() {
          _fieldErrors = e.fieldErrors;
          _error = e.fieldErrors.isEmpty ? e.message : null;
        });
      }
    } finally {
      if (mounted) {
        setState(() => _busy = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Form(
                key: _form,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Icon(Icons.flight_takeoff, size: 48, color: theme.colorScheme.primary),
                    const SizedBox(height: 8),
                    Text('Aviator Round Lab', textAlign: TextAlign.center, style: theme.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w700)),
                    const SizedBox(height: 4),
                    Text(
                      _registering ? 'Create a lab account' : 'Sign in to your lab account',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodyMedium,
                    ),
                    const SizedBox(height: 4),
                    Text(
                      'This is your account on the lab server — not a betting account. Never enter betting-site passwords here.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodySmall?.copyWith(color: theme.hintColor),
                    ),
                    const SizedBox(height: 20),
                    if (_error != null)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
                      ),
                    if (_registering)
                      TextFormField(
                        key: const Key('name'),
                        controller: _name,
                        textInputAction: TextInputAction.next,
                        decoration: InputDecoration(labelText: 'Name', errorText: _fieldErrors['name']),
                        validator: (v) => (v == null || v.trim().isEmpty) ? 'Enter your name.' : null,
                      ),
                    TextFormField(
                      key: const Key('email'),
                      controller: _email,
                      keyboardType: TextInputType.emailAddress,
                      autofillHints: const [AutofillHints.email],
                      textInputAction: TextInputAction.next,
                      decoration: InputDecoration(labelText: 'Email', errorText: _fieldErrors['email']),
                      validator: (v) => (v == null || !v.contains('@')) ? 'Enter a valid email address.' : null,
                    ),
                    TextFormField(
                      key: const Key('password'),
                      controller: _password,
                      obscureText: !_showPassword,
                      autofillHints: [_registering ? AutofillHints.newPassword : AutofillHints.password],
                      textInputAction: _registering ? TextInputAction.next : TextInputAction.done,
                      onFieldSubmitted: (_) => _registering ? null : _submit(),
                      decoration: InputDecoration(
                        labelText: 'Password',
                        helperText: _registering ? 'At least 8 characters with letters and numbers' : null,
                        errorText: _fieldErrors['password'],
                        suffixIcon: IconButton(
                          tooltip: _showPassword ? 'Hide password' : 'Show password',
                          icon: Icon(_showPassword ? Icons.visibility_off : Icons.visibility),
                          onPressed: () => setState(() => _showPassword = !_showPassword),
                        ),
                      ),
                      validator: (v) {
                        if (v == null || v.isEmpty) {
                          return 'Enter your password.';
                        }
                        if (_registering && (v.length < 8 || !RegExp(r'[A-Za-z]').hasMatch(v) || !RegExp(r'\d').hasMatch(v))) {
                          return 'Use at least 8 characters with letters and numbers.';
                        }
                        return null;
                      },
                    ),
                    if (_registering)
                      TextFormField(
                        key: const Key('confirm'),
                        controller: _confirm,
                        obscureText: !_showPassword,
                        textInputAction: TextInputAction.done,
                        onFieldSubmitted: (_) => _submit(),
                        decoration: const InputDecoration(labelText: 'Confirm password'),
                        validator: (v) => v != _password.text ? 'The passwords do not match.' : null,
                      ),
                    const SizedBox(height: 20),
                    FilledButton(
                      onPressed: _busy ? null : _submit,
                      child: _busy
                          ? const SizedBox(height: 18, width: 18, child: CircularProgressIndicator(strokeWidth: 2))
                          : Text(_registering ? 'Create account' : 'Sign in'),
                    ),
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => setState(() {
                                _registering = !_registering;
                                _error = null;
                                _fieldErrors = {};
                              }),
                      child: Text(_registering ? 'Already have an account? Sign in' : 'New here? Create an account'),
                    ),
                    const Divider(height: 32),
                    TextButton.icon(
                      onPressed: () => setState(() => _showServer = !_showServer),
                      icon: const Icon(Icons.dns_outlined, size: 18),
                      label: Text('Server: ${LabScope.of(context).serverAddress}'),
                    ),
                    if (_showServer)
                      TextField(
                        key: const Key('server'),
                        controller: _server,
                        keyboardType: TextInputType.url,
                        decoration: const InputDecoration(
                          labelText: 'Server address',
                          helperText: 'Emulator: http://10.0.2.2:8000 · phone: http://<computer LAN IP>:8000',
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
