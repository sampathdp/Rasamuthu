import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../data/auth_models.dart';

enum SessionStatus { unknown, unauthenticated, authenticated }

class SessionState {
  const SessionState({
    this.status = SessionStatus.unknown,
    this.user,
    this.permissions = const {},
    this.isSuperAdministrator = false,
    this.device = DeviceApproval.unknown,
    this.deviceId,
    this.deviceError,
    this.expiredNotice = false,
    this.viewOnlyAcknowledged = false,
  });

  final SessionStatus status;
  final AppUser? user;
  final Set<String> permissions;
  final bool isSuperAdministrator;
  final DeviceApproval device;

  /// Server ULID of this device, shown on the approval screen.
  final String? deviceId;
  final String? deviceError;

  /// True after the server ended the session (401), to explain why the login screen is shown.
  final bool expiredNotice;

  /// The representative chose to browse while the device awaits approval.
  final bool viewOnlyAcknowledged;

  bool can(String permission) => isSuperAdministrator || permissions.contains(permission);

  bool get deviceActive => device == DeviceApproval.active;

  /// The password was set by an administrator (new account or reset). The server refuses
  /// every other call until the representative chooses their own, so this comes first.
  bool get needsPasswordChange => status == SessionStatus.authenticated && (user?.mustChangePassword ?? false);

  /// Whether the device gate screen must be shown.
  bool get needsDeviceGate =>
      status == SessionStatus.authenticated && !needsPasswordChange && !deviceActive && !viewOnlyAcknowledged;

  SessionState copyWith({
    SessionStatus? status,
    AppUser? user,
    Set<String>? permissions,
    bool? isSuperAdministrator,
    DeviceApproval? device,
    String? deviceId,
    String? deviceError,
    bool clearDeviceError = false,
    bool? expiredNotice,
    bool? viewOnlyAcknowledged,
  }) =>
      SessionState(
        status: status ?? this.status,
        user: user ?? this.user,
        permissions: permissions ?? this.permissions,
        isSuperAdministrator: isSuperAdministrator ?? this.isSuperAdministrator,
        device: device ?? this.device,
        deviceId: deviceId ?? this.deviceId,
        deviceError: clearDeviceError ? null : (deviceError ?? this.deviceError),
        expiredNotice: expiredNotice ?? this.expiredNotice,
        viewOnlyAcknowledged: viewOnlyAcknowledged ?? this.viewOnlyAcknowledged,
      );
}

final sessionProvider = NotifierProvider<SessionController, SessionState>(SessionController.new);

/// Owns the sign-in lifecycle: restore, login, device status, expiry and logout.
class SessionController extends Notifier<SessionState> {
  bool _restoring = false;

  @override
  SessionState build() => const SessionState();

  /// Restores a stored token by calling `auth/me`. Called once at start-up.
  Future<void> restore() async {
    if (_restoring) return;
    _restoring = true;
    try {
      final token = await ref.read(tokenStoreProvider).read();
      if (token == null || token.isEmpty) {
        state = const SessionState(status: SessionStatus.unauthenticated);
        return;
      }
      try {
        final me = await ref.read(authRepositoryProvider).me();
        state = SessionState(
          status: SessionStatus.authenticated,
          user: me.user,
          permissions: me.permissions,
          isSuperAdministrator: me.isSuperAdministrator,
        );
        await refreshDevice();
      } on ApiException catch (e) {
        if (e.kind == ApiFailureKind.unauthenticated) {
          await ref.read(tokenStoreProvider).clear();
          state = const SessionState(status: SessionStatus.unauthenticated, expiredNotice: true);
        } else {
          // Offline at start-up: keep the token, but the profile is unknown. Show the login
          // screen with the error rather than pretending to be signed in.
          state = SessionState(status: SessionStatus.unauthenticated, deviceError: e.userMessage);
        }
      }
    } finally {
      _restoring = false;
    }
  }

  /// Throws [ApiException] on failure so the login form can show the message.
  Future<void> login(String login, String password) async {
    final repo = ref.read(authRepositoryProvider);
    final result = await repo.login(login, password);
    if (result.token.isEmpty) {
      throw ApiException(kind: ApiFailureKind.server, message: 'The server did not return a token.');
    }
    await ref.read(tokenStoreProvider).save(result.token, result.expiresAt);
    state = SessionState(
      status: SessionStatus.authenticated,
      user: result.user,
      permissions: result.permissions,
    );
    await refreshDevice();
  }

  /// Sets the representative's own password, then reloads the profile (which clears
  /// [SessionState.needsPasswordChange]) and registers the device.
  /// Throws [ApiException] on failure so the form can show the message.
  Future<void> changePassword({required String currentPassword, required String newPassword}) async {
    final repo = ref.read(authRepositoryProvider);
    await repo.changePassword(currentPassword: currentPassword, newPassword: newPassword);
    final me = await repo.me();
    state = state.copyWith(user: me.user, permissions: me.permissions, isSuperAdministrator: me.isSuperAdministrator);
    await refreshDevice();
  }

  /// Registers (or refreshes) the device to learn its approval status.
  Future<void> refreshDevice() async {
    if (state.status != SessionStatus.authenticated || state.needsPasswordChange) return;
    if (!state.can(Perm.mobileSync)) {
      state = state.copyWith(device: DeviceApproval.notPermitted, clearDeviceError: true);
      return;
    }
    try {
      final reg = await ref.read(authRepositoryProvider).registerDevice();
      state = state.copyWith(device: reg.status, deviceId: reg.deviceId, clearDeviceError: true);
    } on ApiException catch (e) {
      if (e.kind == ApiFailureKind.unauthenticated) return;
      state = state.copyWith(device: DeviceApproval.error, deviceError: e.userMessage);
    }
  }

  void continueViewOnly() => state = state.copyWith(viewOnlyAcknowledged: true);

  Future<void> logout() async {
    try {
      await ref.read(authRepositoryProvider).logout();
    } on ApiException {
      // The token is removed locally whatever the server answers.
    }
    await ref.read(tokenStoreProvider).clear();
    state = const SessionState(status: SessionStatus.unauthenticated);
  }

  /// Called by the API client on any 401.
  Future<void> handleUnauthenticated() async {
    if (state.status == SessionStatus.unauthenticated) return;
    await ref.read(tokenStoreProvider).clear();
    state = const SessionState(status: SessionStatus.unauthenticated, expiredNotice: true);
  }
}
