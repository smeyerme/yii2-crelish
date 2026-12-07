<?php

namespace giantbits\crelish\components;

use Yii;
use yii\base\Action;
use yii\db\Query;
use yii\helpers\Inflector;
use yii\web\Response;
use yii\web\User;

/**
 * Who may use the Crelish admin.
 *
 * The admin requires a logged-in user with role >= ADMIN_ROLE. Every
 * controller extending CrelishBaseController is guarded in its beforeAction()
 * (see guard()); admin controllers that extend another base class add
 * editorRule() (or adminRule() for admin-only ones such as the API) to their
 * AccessControl. Only the routes in PUBLIC_ROUTES are reachable without a role.
 *
 * Roles below admin (optional, params crelish.access):
 *   'minRole' => 5,                       lowest role that may use the admin at all
 *   'routes'  => ['page' => 5, 'translation' => 7, 'translation/translate' => 5, ...]
 *                controller id (kebab-case), or controller/action, => lowest role;
 *                a controller not listed stays admin only, so a new controller is
 *                never opened by accident
 *   'ctypes'  => ['user' => 7, ...]      content types that need a higher role on the
 *                content and clone controllers (ctype parameter, also the one the
 *                content controller remembers in the session)
 * Without the setting only admins get in, as before.
 *
 * Users below admin may manage user accounts (if their role reaches the user
 * controller) only up to their own role: see mayManageUser().
 */
final class CrelishAccess
{
  public const ADMIN_ROLE = 9;

  /**
   * Admin-module routes (controller id / action id) that are public by design, with the reason.
   * Their own controller rules still apply (e.g. AccessControl in AssetController, TrackController).
   */
  public const PUBLIC_ROUTES = [
    'user/login' => 'the login form itself',
    'user/logout' => 'ends the session; must also work for logged-in users without the admin role',
    'user/forgot' => '"forgot password?": mails a one-time link (CrelishPasswordLink, rate limited)',
    'user/reset' => 'sets the password through a one-time link (token in the address)',
    'asset/glide' => 'resized images for the public frontend (img src/srcset)',
    'asset/download' => 'asset downloads linked from the public frontend',
    'track/click' => 'click tracking beacon of the public frontend (signed tokens, rate limited)',
  ];

  /**
   * Controllers that work on the content type in ctype; for them the ctypes rules apply.
   * Elsewhere a ctype is only the one CrelishBaseController::init() remembers in the
   * session and puts back into $_GET on every admin page, and means nothing.
   */
  private const CTYPE_CONTROLLERS = ['content', 'clone'];

  public static function isPublicRoute(string $route): bool
  {
    return array_key_exists($route, self::PUBLIC_ROUTES);
  }

  /**
   * The logged-in user's role, null for guests and non-numeric roles.
   */
  public static function role(?User $user = null): ?int
  {
    $user ??= Yii::$app->has('user') ? Yii::$app->getUser() : null;

    if ($user === null || $user->getIsGuest()) {
      return null;
    }

    $role = $user->getIdentity()->role ?? null;

    return is_numeric($role) ? (int)$role : null;
  }

  /**
   * Logged in with the admin role.
   */
  public static function isAdmin(?User $user = null): bool
  {
    $role = self::role($user);

    return $role !== null && $role >= self::ADMIN_ROLE;
  }

  /**
   * Lowest role that may use the admin at all (params crelish.access.minRole, default admin).
   */
  public static function minRole(): int
  {
    $min = self::config()['minRole'] ?? self::ADMIN_ROLE;

    return is_numeric($min) ? min((int)$min, self::ADMIN_ROLE) : self::ADMIN_ROLE;
  }

  /**
   * Logged in with a role that may use the admin (some of it).
   */
  public static function canUseAdmin(?User $user = null): bool
  {
    $role = self::role($user);

    return $role !== null && $role >= self::minRole();
  }

  /**
   * Lowest role for a route ("controller/action") and, optionally, a content type.
   */
  public static function requiredRole(string $route, ?string $ctype = null): int
  {
    $config = self::config();
    [$controller, $action] = array_pad(explode('/', $route, 2), 2, '');
    $controller = self::normalizeId($controller);
    $action = self::normalizeId($action);

    $routes = [];
    foreach ((array)($config['routes'] ?? []) as $id => $role) {
      $routes[implode('/', array_map([self::class, 'normalizeId'], explode('/', (string)$id, 2)))] = (int)$role;
    }
    // A rule for the single action wins over the one for its controller.
    $required = $routes[$controller . '/' . $action] ?? $routes[$controller] ?? self::ADMIN_ROLE;

    if ($ctype !== null && $ctype !== '' && in_array($controller, self::CTYPE_CONTROLLERS, true)) {
      $ctypes = array_change_key_case((array)($config['ctypes'] ?? []), CASE_LOWER);
      if (isset($ctypes[strtolower($ctype)])) {
        $required = max($required, (int)$ctypes[strtolower($ctype)]);
      }
    }

    return min(max($required, self::minRole()), self::ADMIN_ROLE);
  }

  /**
   * May the logged-in user open this route (with this content type)?
   */
  public static function canAccess(string $route, ?string $ctype = null, ?User $user = null): bool
  {
    $role = self::role($user);

    return $role !== null && $role >= self::requiredRole($route, $ctype);
  }

  /**
   * May the logged-in user give this role to an account, or edit an account
   * that has it? Admins may do anything; everyone else up to their own role.
   */
  public static function mayManageUser(mixed $targetRole, ?User $user = null): bool
  {
    if (self::isAdmin($user)) {
      return true;
    }

    $role = self::role($user);
    if ($role === null) {
      return false;
    }

    return !is_numeric($targetRole) || (int)$targetRole <= $role;
  }

  /**
   * AccessControl rule for admin-only controllers that do not extend CrelishBaseController.
   */
  public static function adminRule(array $rule = []): array
  {
    return array_merge([
      'allow' => true,
      'roles' => ['@'],
      'matchCallback' => static fn() => self::isAdmin(),
    ], $rule);
  }

  /**
   * AccessControl rule for admin controllers outside CrelishBaseController that
   * editors may use as far as params crelish.access allows (see canAccess()).
   */
  public static function editorRule(array $rule = []): array
  {
    return array_merge([
      'allow' => true,
      'roles' => ['@'],
      'matchCallback' => static fn($rule, $action) => self::canAccess($action->controller->id . '/' . $action->id, self::requestCtype())
        && self::mayOpenUserRecord($action->controller->id . '/' . $action->id, self::requestCtype()),
    ], $rule);
  }

  /**
   * Admin guard for CrelishBaseController::beforeAction().
   *
   * Public routes and admins pass. Otherwise the action is stopped (false):
   * AJAX/JSON requests get a bare 403, guests are sent to the login form,
   * logged-in users without the admin role to the home page.
   */
  public static function guard(Action $action): bool
  {
    $route = $action->controller->id . '/' . $action->id;

    if (self::isPublicRoute($route) || self::isAdmin()) {
      return true;
    }

    $ctype = self::requestCtype();
    if (self::canAccess($route, $ctype) && self::mayOpenUserRecord($route, $ctype)) {
      return true;
    }

    $request = Yii::$app->getRequest();
    $response = Yii::$app->getResponse();
    $user = Yii::$app->getUser();

    if (self::wantsJson($request)) {
      $response->format = Response::FORMAT_JSON;
      $response->data = ['success' => false, 'error' => 'Forbidden'];
      $response->setStatusCode(403);
      return false;
    }

    if ($user->getIsGuest()) {
      if ($user->enableSession && $request->getIsGet()) {
        $user->setReturnUrl($request->getUrl());
      }

      $response->redirect($user->loginUrl ?? ['/crelish/user/login']);
      return false;
    }

    // A refused content type is forgotten: init() would otherwise put it back into every
    // later request, and "Inhalte" (content/index without ctype) would stay closed.
    if ($ctype !== null && in_array(explode('/', $route, 2)[0], self::CTYPE_CONTROLLERS, true) && Yii::$app->has('session')) {
      Yii::$app->getSession()->remove('ctype');
    }

    // Editors who may not open this page go back to the dashboard, everyone else home.
    if (self::canUseAdmin() && self::canAccess('dashboard/index') && $route !== 'dashboard/index') {
      if (Yii::$app->has('session')) {
        Yii::$app->getSession()->setFlash('warning', Yii::t('crelish', 'You do not have access to this page.'));
      }
      $response->redirect(['/crelish/dashboard/index']);
      return false;
    }

    $response->redirect(['/']);
    return false;
  }

  /**
   * Opening or deleting a user account above one's own role is stopped
   * (user/update, user/delete, and content/update|delete with ctype user).
   */
  private static function mayOpenUserRecord(string $route, ?string $ctype): bool
  {
    [$controller, $action] = array_pad(explode('/', $route, 2), 2, '');
    $isUserRecord = in_array($action, ['update', 'delete'], true)
      && ($controller === 'user' || ($controller === 'content' && strtolower((string)$ctype) === 'user'));

    if (!$isUserRecord || self::isAdmin()) {
      return true;
    }

    $uuid = Yii::$app->getRequest()->get('uuid');
    if (!is_string($uuid) || $uuid === '') {
      return true;
    }

    try {
      $targetRole = (new Query())->select('role')->from('{{%user}}')->where(['uuid' => $uuid])->scalar();
    } catch (\Throwable $e) {
      return false;
    }

    return self::mayManageUser($targetRole === false ? null : $targetRole);
  }

  /**
   * The content type of the request (query parameter ctype), if any.
   */
  private static function requestCtype(): ?string
  {
    $request = Yii::$app->getRequest();
    if (!$request instanceof \yii\web\Request) {
      return null;
    }

    $ctype = $request->get('ctype');

    return is_string($ctype) ? $ctype : null;
  }

  private static function config(): array
  {
    $config = Yii::$app->params['crelish']['access'] ?? [];

    return is_array($config) ? $config : [];
  }

  private static function normalizeId(string $id): string
  {
    return Inflector::camel2id($id);
  }

  private static function wantsJson(\yii\base\Request $request): bool
  {
    if (!$request instanceof \yii\web\Request) {
      return false;
    }

    return $request->getIsAjax() || str_contains(strtolower((string)$request->getHeaders()->get('Accept', '')), 'application/json');
  }
}
