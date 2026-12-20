package cero.core;

import cero.http.Handler;
import cero.http.HttpException;
import cero.http.HttpMethod;
import cero.http.HttpStatus;
import cero.http.Request;
import cero.http.Response;

import java.lang.reflect.InvocationTargetException;
import java.lang.reflect.Method;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.StringJoiner;
import java.util.concurrent.ConcurrentHashMap;

final class Dispatcher implements Handler {

    private final Router router;
    private final Registry registry;
    private final List<Middleware> middleware;
    private final Authenticator authenticator;
    private final List<Recovery> recoveries;
    private final Map<Class<?>, Object> controllers = new ConcurrentHashMap<>();

    private final Middleware.Chain chain;

    private final Messages messages;

    private final Handler fallback;

    private final Idempotente idempotente;

    Dispatcher(Router router, Registry registry, List<Middleware> middleware,
               Authenticator authenticator, Messages messages,
               Handler fallback, Idempotencia idempotencia) {
        this.idempotente = idempotencia == null ? null : new Idempotente(idempotencia, this::respuestaA);
        this.messages = messages;
        this.fallback = fallback;
        this.router = router;
        this.registry = registry;
        this.middleware = List.copyOf(middleware);
        this.authenticator = authenticator;
        this.recoveries = collectRecoveries(router);
        this.chain = buildChain();
    }

    @Override
    public void handle(Request request, Response response) {
        Router.Match match = router.resolve(request.method(), request.path());
        var context = new Context(request, response,
                match == null ? Map.of() : match.pathVariables(),
                match == null ? null : match.route(),
                match != null && match.methodNotAllowed());
        context.messages(messages);
        Current.enter(context);
        try {
            if (authenticator != null && match != null && !match.methodNotAllowed()) {
                context.principal(authenticator.authenticate(context));
            }
            Object outcome = chain.proceed(context);
            render(outcome, context);
        } catch (Throwable failure) {
            recover(failure, context);
        } finally {
            Current.exit();
        }
    }

    private Middleware.Chain buildChain() {
        Middleware.Chain terminal = ctx -> {
            if (ctx.methodNotAllowed()) {
                ctx.response().header("Allow", allowHeader(ctx.path()));
                throw new HttpException(405, "método no permitido en " + ctx.path());
            }
            if (ctx.route() == null) {
                if (fallback == null) {
                    throw new HttpException(404, "no existe " + ctx.path());
                }
                return ejecutar(c -> {
                    fallback.handle(c.request(), c.response());
                    return null;
                }, ctx);
            }
            Object outcome = ejecutar(preparar(ctx.route(), ctx), ctx);
            render(outcome, ctx);
            return outcome;
        };
        Middleware.Chain built = terminal;
        for (int i = middleware.size() - 1; i >= 0; i--) {
            Middleware step = middleware.get(i);
            Middleware.Chain next = built;
            built = ctx -> step.handle(ctx, next);
        }
        return built;
    }

    private Object ejecutar(Endpoint accion, Context ctx) throws Exception {
        return idempotente == null ? accion.handle(ctx) : idempotente.atender(ctx, accion);
    }

    private Endpoint preparar(RouteEntry route, Context context) {
        if (route.isLambda()) {
            return route.endpoint();
        }
        authorize(route, context);
        Object controller = controllers.computeIfAbsent(route.controller(), registry::create);
        Object[] argumentos = Binder.argumentos(route.plan(), context);
        return contexto -> {
            try {
                return route.action().invoke(controller, argumentos);
            } catch (InvocationTargetException wrapped) {
                Throwable cause = wrapped.getCause();
                if (cause instanceof Exception failure) {
                    throw failure;
                }
                throw new IllegalStateException(cause);
            }
        };
    }

    private void authorize(RouteEntry route, Context context) {
        if (!route.requiresAuth()) {
            return;
        }
        Principal principal = context.principal();
        if (principal == null) {
            throw new HttpException(401, "se requiere autenticación");
        }
        String[] roles = route.allowedRoles();
        if (roles == null) {
            return;
        }
        for (String allowed : roles) {
            if (principal.hasRole(allowed)) {
                return;
            }
        }
        throw new HttpException(403, "rol insuficiente");
    }

    static void render(Object outcome, Context context) throws Exception {
        Response response = context.response();
        if (response.committed()) {
            return;
        }
        Result result = asResult(outcome);
        response.status(result.statusCode());
        result.extraHeaders().forEach(response::header);

        switch (result.kind()) {
            case TEXT -> response.text(result.payload());
            case HTML -> response.html(result.payload());
            case JSON -> response.json(result.payload());
            case REDIRECT -> response.redirect(result.payload());
            case REDIRECT_EXTERNAL -> response.redirectExternal(result.payload());
            case EMPTY -> response.send(new byte[0]);
            case BINARY -> response.send(result.bytes());
        }
    }

    static Result asResult(Object outcome) {
        Result formado = switch (outcome) {
            case null -> Result.noContent();
            case Result result -> result;
            case CharSequence text -> Result.text(text.toString());
            default -> Result.json(outcome);
        };
        if (!posible(formado.statusCode())) {
            throw new HttpException(500, "estado " + formado.statusCode() + " fuera de 100 a 599");
        }
        return formado;
    }

    private static boolean posible(int estado) {
        return estado >= 100 && estado <= 599;
    }

    private void recover(Throwable failure, Context context) {
        if (context.response().committed()) {
            return;
        }
        Result recuperado = recuperado(failure, context);
        if (recuperado != null) {
            try {
                render(recuperado, context);
                return;
            } catch (Exception ignored) {
                if (context.response().committed()) {
                    return;
                }
            }
        }
        try {
            render(deError(failure, context.path()), context);
        } catch (Exception ignored) {
        }
    }

    private Result respuestaA(Throwable failure, Context context) {
        Result recuperado = recuperado(failure, context);
        return recuperado != null ? recuperado : deError(failure, context.path());
    }

    private Result recuperado(Throwable failure, Context context) {
        for (Recovery recovery : recoveries) {
            if (recovery.type().isInstance(failure)) {
                try {
                    Object controller = controllers.computeIfAbsent(recovery.controller(), registry::create);
                    recovery.action().setAccessible(true);
                    return asResult(recovery.action().invoke(controller, recoveryArguments(recovery, failure, context)));
                } catch (Exception ignored) {
                    return null;
                }
            }
        }
        return null;
    }

    static Result deError(Throwable failure, String path) {
        int status = failure instanceof HttpException http && posible(http.status()) ? http.status() : 500;
        String message = status == 500 ? "error interno" : failure.getMessage();
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("error", HttpStatus.reason(status));
        body.put("message", message == null ? "" : message);
        body.put("path", path);
        if (failure instanceof ValidationException invalid) {
            body.put("fields", invalid.problems());
        }
        return Result.json(body).status(status).header("Content-Type", "application/json");
    }

    private static Object[] recoveryArguments(Recovery recovery, Throwable failure, Context context) {
        Class<?>[] parameters = recovery.action().getParameterTypes();
        Object[] arguments = new Object[parameters.length];
        for (int i = 0; i < parameters.length; i++) {
            arguments[i] = parameters[i] == Context.class ? context
                    : parameters[i].isInstance(failure) ? failure : null;
        }
        return arguments;
    }

    private String allowHeader(String path) {
        var joined = new StringJoiner(", ");
        for (HttpMethod verb : router.allowedFor(path)) {
            joined.add(verb.name());
        }
        return joined.toString();
    }

    private static List<Recovery> collectRecoveries(Router router) {
        List<Recovery> found = new ArrayList<>();
        for (RouteEntry route : router.routes()) {
            if (route.isLambda()) {
                continue;
            }
            for (Method method : route.controller().getDeclaredMethods()) {
                OnError marker = method.getAnnotation(OnError.class);
                if (marker != null && found.stream().noneMatch(item -> item.action().equals(method))) {
                    found.add(new Recovery(marker.value(), route.controller(), method));
                }
            }
        }
        found.sort((left, right) -> left.type().isAssignableFrom(right.type()) ? 1 : -1);
        return found;
    }

    private record Recovery(Class<? extends Throwable> type, Class<?> controller, Method action) {
    }
}
