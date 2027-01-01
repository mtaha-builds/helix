/**
 * Helix Real User Monitoring (RUM) collector.
 *
 * This is the unminified source for includes/Features/PerformanceLab/rum.js.
 * The minified version shipped in that location is produced by running
 * `npm run build` against this file. Equivalent behaviour line-for-line.
 *
 * Collects Core Web Vitals (LCP, CLS, INP, FCP, TTFB) on the client with
 * PerformanceObserver and sends a single beacon to the endpoint configured
 * via window.helixRum. Respects the sample rate (helixRum.s) and only
 * sends once per page, at the first visibility/pagehide event.
 *
 * @package Helix
 * @license GPL-2.0-or-later
 */
(function (w, d, n) {
	var c = w.helixRum;
	var P = w.PerformanceObserver;
	if (!c || !P || !n.sendBeacon || 100 * Math.random() >= c.s) {
		return;
	}

	var metrics = {};
	var clsValue = 0;
	var clsCurrent = 0;
	var clsEntries = [];
	var interactions = {};
	var sent = 0;

	function observe(type, handler, extra) {
		try {
			var po = new P(function (list) {
				list.getEntries().forEach(handler);
			});
			extra = extra || {};
			extra.type = type;
			extra.buffered = true;
			po.observe(extra);
		} catch (e) {
			// Ignore observer errors on unsupported browsers.
		}
	}

	observe('largest-contentful-paint', function (entry) {
		metrics.lcp = entry.startTime;
	});

	observe('paint', function (entry) {
		if ('first-contentful-paint' === entry.name) {
			metrics.fcp = entry.startTime;
		}
	});

	observe('layout-shift', function (entry) {
		if (entry.hadRecentInput) {
			return;
		}
		var first = clsEntries[0];
		var last = clsEntries[clsEntries.length - 1];
		if (first && entry.startTime - last.startTime < 1000 && entry.startTime - first.startTime < 5000) {
			clsEntries.push(entry);
			clsCurrent += entry.value;
		} else {
			clsEntries = [entry];
			clsCurrent = entry.value;
		}
		if (clsCurrent > clsValue) {
			clsValue = clsCurrent;
		}
		metrics.cls = clsValue;
	});

	observe('event', function (entry) {
		var id = entry.interactionId;
		if (id) {
			interactions[id] = Math.max(interactions[id] || 0, entry.duration);
		}
	}, { durationThreshold: 40 });

	observe('first-input', function (entry) {
		var id = entry.interactionId || 'f';
		interactions[id] = Math.max(interactions[id] || 0, entry.duration);
	});

	function flush() {
		if (sent) {
			return;
		}
		sent = 1;
		var values = Object.keys(interactions).map(function (k) { return interactions[k]; }).sort(function (a, b) { return b - a; });
		if (values.length) {
			metrics.inp = values[Math.min(values.length - 1, Math.floor(values.length / 50))];
		}
		var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
		if (nav && nav.responseStart > 0) {
			metrics.ttfb = nav.responseStart;
		}
		var width = w.innerWidth || 0;
		var effectiveType = n.connection && n.connection.effectiveType;
		var payload = {
			p: location.pathname,
			t: c.t,
			d: width < 768 ? 'mobile' : width < 1024 ? 'tablet' : 'desktop',
			n: effectiveType || ''
		};
		for (var key in metrics) {
			payload[key] = 'cls' === key ? Math.round(10000 * metrics[key]) / 10000 : Math.round(metrics[key]);
		}
		try {
			n.sendBeacon(c.u, new Blob([JSON.stringify(payload)], { type: 'text/plain' }));
		} catch (e) {
			// Ignore transport errors.
		}
	}

	d.addEventListener('visibilitychange', function () {
		if ('hidden' === d.visibilityState) {
			flush();
		}
	});
	w.addEventListener('pagehide', flush);
}(window, document, navigator));
