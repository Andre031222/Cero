package cero.core;

import cero.http.HttpException;

import java.net.Inet4Address;
import java.net.InetAddress;
import java.time.Duration;
import java.util.Collections;
import java.util.HexFormat;
import java.util.LinkedHashMap;
import java.util.Map;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.function.Function;
import java.util.function.Predicate;

public final class RateLimit implements Middleware {

    private static final int SWEEP_EVERY = 512;

    private final int max;
    private final long windowMillis;
    private final Map<String, Bucket> buckets = Collections.synchronizedMap(
            new LinkedHashMap<>(16, 0.75f, true) {
                @Override
                protected boolean removeEldestEntry(Map.Entry<String, Bucket> masAntigua) {
                    return size() > maxClaves;
                }
            });
    private final AtomicInteger sinceSweep = new AtomicInteger();

    private int maxClaves = 100_000;
    private Function<Context, String> key = context -> red(context.request().remoteAddress());
    private Predicate<Context> skip = context -> false;

    private RateLimit(int max, long windowMillis) {
        if (max < 1) {
            throw new IllegalArgumentException("el máximo debe ser al menos 1");
        }
        this.max = max;
        this.windowMillis = windowMillis;
    }

    public static RateLimit perMinute(int max) {
        return new RateLimit(max, Duration.ofMinutes(1).toMillis());
    }

    public static RateLimit perSecond(int max) {
        return new RateLimit(max, 1_000);
    }

    public static RateLimit of(int max, Duration window) {
        return new RateLimit(max, window.toMillis());
    }

    public RateLimit keyBy(Function<Context, String> value) {
        key = value;
        return this;
    }

    public RateLimit skipWhen(Predicate<Context> value) {
        skip = value;
        return this;
    }

    RateLimit maxClaves(int value) {
        maxClaves = value;
        return this;
    }

    public int tracked() {
        return buckets.size();
    }

    public void reset() {
        buckets.clear();
    }

    @Override
    public Object handle(Context context, Chain chain) throws Exception {
        if (skip.test(context)) {
            return chain.proceed(context);
        }
        sweepOccasionally();

        String identity = key.apply(context);
        long now = System.currentTimeMillis();
        Bucket bucket = buckets.computeIfAbsent(identity, ignored -> new Bucket(now));

        boolean allowed;
        double used;
        synchronized (bucket) {
            bucket.roll(now, windowMillis);
            used = bucket.estimate(now, windowMillis);
            allowed = used < max;
            if (allowed) {
                bucket.current++;
                used++;
            }
        }

        int remaining = allowed ? (int) Math.max(0, max - Math.ceil(used)) : 0;
        context.response()
                .header("X-RateLimit-Limit", String.valueOf(max))
                .header("X-RateLimit-Remaining", String.valueOf(remaining));

        if (!allowed) {
            long retryAfter = Math.max(1, (windowMillis - (now - bucket.start)) / 1_000);
            context.response().header("Retry-After", String.valueOf(retryAfter));
            throw new HttpException(429, "demasiadas peticiones; reintenta en " + retryAfter + " s");
        }
        return chain.proceed(context);
    }

    static String red(String direccion) {
        if (direccion == null || direccion.indexOf(':') < 0) {
            return direccion;
        }
        try {
            InetAddress literal = InetAddress.ofLiteral(direccion.replaceFirst("%.*", ""));
            return literal instanceof Inet4Address
                    ? literal.getHostAddress()
                    : HexFormat.of().formatHex(literal.getAddress(), 0, 8) + "/64";
        } catch (IllegalArgumentException noEsLiteral) {
            return direccion;
        }
    }

    private void sweepOccasionally() {
        if (sinceSweep.incrementAndGet() < SWEEP_EVERY) {
            return;
        }
        sinceSweep.set(0);
        long cutoff = System.currentTimeMillis() - windowMillis * 2;
        buckets.values().removeIf(bucket -> bucket.start < cutoff);
    }

    private static final class Bucket {

        private long start;
        private int current;
        private int previous;

        Bucket(long start) {
            this.start = start;
        }

        void roll(long now, long windowMillis) {
            long elapsed = now - start;
            if (elapsed < windowMillis) {
                return;
            }
            if (elapsed < windowMillis * 2) {
                previous = current;
                current = 0;
                start += windowMillis;
                return;
            }
            previous = 0;
            current = 0;
            start = now;
        }

        double estimate(long now, long windowMillis) {
            double weight = 1.0 - (double) (now - start) / windowMillis;
            return previous * Math.max(0, weight) + current;
        }
    }
}
