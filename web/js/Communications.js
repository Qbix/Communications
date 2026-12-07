/**
 * Communications plugin client-side API.
 * Provides helpers for subscribing to mailing lists and
 * wrapping tracked links client-side.
 *
 * @module Communications
 */
(function (Q, $, window) {

var Communications = Q.plugins.Communications = {

	/**
	 * Subscribe the logged-in user to a mailing list.
	 *
	 * @method subscribeToList
	 * @param {String} publisherId  Owner of the list stream
	 * @param {String} streamName   Communications/list stream name
	 * @param {Function} [callback]
	 */
	subscribeToList: function (publisherId, streamName, callback) {
		Q.req('Communications/list/subscribe', ['result'], function (err, data) {
			if (err) { return callback && callback(err); }
			callback && callback(null, data.slots.result);
		}, {
			method: 'post',
			fields: { publisherId: publisherId, streamName: streamName }
		});
	},

	/**
	 * Unsubscribe the logged-in user from a mailing list.
	 *
	 * @method unsubscribeFromList
	 * @param {String} publisherId
	 * @param {String} streamName
	 * @param {String} [channel]   'email', 'mobile', or 'all' (default)
	 * @param {Function} [callback]
	 */
	unsubscribeFromList: function (publisherId, streamName, channel, callback) {
		if (typeof channel === 'function') { callback = channel; channel = 'all'; }
		Q.req('Communications/list/unsubscribe', ['result'], function (err, data) {
			if (err) { return callback && callback(err); }
			callback && callback(null, data.slots.result);
		}, {
			method: 'post',
			fields: { publisherId: publisherId, streamName: streamName, channel: channel || 'all' }
		});
	},

	/**
	 * Wrap a URL with the click-tracking redirect.
	 * Used when building links in browser-side email previews.
	 *
	 * @method trackUrl
	 * @param {String} url        Destination URL
	 * @param {String} messageId  Message ID from the embed context
	 * @return {String}
	 */
	trackUrl: function (url, messageId) {
		if (!Q.Communications || !Q.Communications.tracking || !Q.Communications.tracking.clicks) {
			return url;
		}
		var base = Q.action('Communications/track/click/' + encodeURIComponent(messageId));
		return base + '?url=' + encodeURIComponent(url);
	},

	/**
	 * Tool: subscription toggle button.
	 * Replaces any element with class "Communications_subscribe_tool".
	 */
	Q_tool_define: function () {
		Q.Tool.define('Communications/subscribe', function (options) {
			var tool = this;
			var $el  = $(tool.element);
			var pub  = options.publisherId;
			var name = options.streamName;

			$el.on('click', 'button', function () {
				var $btn = $(this);
				var subscribed = $btn.hasClass('Q_subscribed');

				if (subscribed) {
					Communications.unsubscribeFromList(pub, name, 'all', function (err) {
						if (!err) { $btn.removeClass('Q_subscribed').text('Subscribe'); }
					});
				} else {
					Communications.subscribeToList(pub, name, function (err) {
						if (!err) { $btn.addClass('Q_subscribed').text('Subscribed'); }
					});
				}
			});
		});
	}

};

})(Q, jQuery, window);
