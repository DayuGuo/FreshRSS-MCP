<?php
declare(strict_types=1);

namespace FreshRSSMCP;

use DateTimeImmutable;
use FreshRSS_BooleanSearch;
use FreshRSS_Context;
use FreshRSS_Entry;
use FreshRSS_Factory;
use FreshRSS_Feed;
use InvalidArgumentException;
use Minz_User;

final class Reader {
	public static function call(string $username, string $tool, array $args): array {
		if ($username === '' || $username === Minz_User::INTERNAL_USER) {
			throw new InvalidArgumentException('A named FreshRSS account is required.');
		}
		FreshRSS_Context::initUser($username);
		if (!FreshRSS_Context::hasUserConf() || !FreshRSS_Context::userConf()->enabled || Minz_User::name() !== $username
			|| !\FreshRSS_Auth::accessNeedsLogin()) {
			throw new InvalidArgumentException('FreshRSS account access is no longer available.');
		}
		// Resolve relative date expressions in the same timezone as the reader's FreshRSS UI.
		date_default_timezone_set(FreshRSS_Context::userConf()->timezone ?: FreshRSS_Context::defaultTimeZone());
		$allowed = match ($tool) {
			'list_feeds' => [],
			'search' => ['query', 'feed_id', 'category_id', 'unread_only', 'starred_only', 'limit', 'cursor', 'since', 'until'],
			'fetch' => ['id'],
			default => throw new InvalidArgumentException('Unknown FreshRSS tool.'),
		};
		if (array_diff(array_keys($args), $allowed) !== []) {
			throw new InvalidArgumentException('Unexpected tool argument.');
		}
		if ($tool === 'list_feeds') {
			$feeds = [];
			foreach (FreshRSS_Factory::createCategoryDao($username)->listCategories() as $category) {
				foreach ($category->feeds() as $feed) {
					$feeds[] = [
						'id' => $feed->id(), 'name' => self::feedName($feed),
						'category_id' => $category->id(), 'category' => self::text($category->name()),
						'unread' => $feed->nbNotRead(),
					];
				}
			}
			return ['feeds' => $feeds];
		}
		$entries = FreshRSS_Factory::createEntryDao($username);
		if ($tool === 'fetch') {
			$id = self::articleId($args['id'] ?? null);
			$entry = $entries->searchById($id);
			if ($entry === null) {
				throw new InvalidArgumentException('Article not found in this account. It may have expired.');
			}
			$source = FreshRSS_Factory::createFeedDao($username)->searchById($entry->feedId());
			$content = self::text($entry->content(false));
			return self::summary($entry, $source) + [
				'text' => mb_substr($content, 0, 18000, 'UTF-8'),
				'truncated' => mb_strlen($content, 'UTF-8') > 18000,
			];
		}

		$limit = $args['limit'] ?? 10;
		if (!is_int($limit) || $limit < 1 || $limit > 50) {
			throw new InvalidArgumentException('limit must be an integer between 1 and 50.');
		}
		foreach (['unread_only', 'starred_only'] as $key) {
			if (array_key_exists($key, $args) && !is_bool($args[$key])) {
				throw new InvalidArgumentException("$key must be a boolean.");
			}
		}
		foreach (['feed_id', 'category_id'] as $key) {
			if (array_key_exists($key, $args) && (!is_int($args[$key]) || $args[$key] < 1)) {
				throw new InvalidArgumentException("$key must be a positive integer.");
			}
		}
		if (isset($args['feed_id'], $args['category_id'])) {
			throw new InvalidArgumentException('Choose either feed_id or category_id.');
		}
		$query = $args['query'] ?? '';
		if (!is_string($query) || strlen($query) > 1024) {
			throw new InvalidArgumentException('query must be a string of up to 1024 bytes.');
		}
		$minimum = array_key_exists('since', $args) ? self::microseconds($args['since']) : 0;
		$until = array_key_exists('until', $args) ? self::microseconds($args['until']) : null;
		if ($until !== null && $until <= $minimum) {
			throw new InvalidArgumentException('until must be later than since.');
		}
		$maximum = $until === null ? null : $until - 1;
		if (array_key_exists('cursor', $args)) {
			$cursor = (int)self::articleId($args['cursor']);
			$maximum = min($maximum ?? PHP_INT_MAX, $cursor);
		}
		if ($maximum !== null && ($maximum < $minimum || $maximum === 0)) {
			return ['articles' => [], 'next_cursor' => null];
		}
		$state = ($args['unread_only'] ?? false) ? FreshRSS_Entry::STATE_NOT_READ : FreshRSS_Entry::STATE_ALL;
		if ($args['starred_only'] ?? false) {
			$state |= FreshRSS_Entry::STATE_FAVORITE;
		}
		$type = isset($args['feed_id']) ? 'f' : (isset($args['category_id']) ? 'c' : 'A');
		try {
			$filters = $query === '' ? null : new FreshRSS_BooleanSearch($query);
		} catch (\Minz_BadRequestException) {
			throw new InvalidArgumentException('FreshRSS could not parse this search expression.');
		}
		$matches = $entries->listWhere($type, $args['feed_id'] ?? $args['category_id'] ?? 0,
			$state, $filters, id_min: (string)$minimum, id_max: (string)($maximum ?? 0), limit: $limit + 1);
		$feedDao = FreshRSS_Factory::createFeedDao($username);
		$sources = [];
		$articles = [];
		$nextCursor = null;
		foreach ($matches as $entry) {
			if (count($articles) === $limit) {
				// FreshRSS's id_max boundary is inclusive; continue at the first unseen result.
				$nextCursor = $entry->id();
				break;
			}
			$source = $sources[$entry->feedId()] ??= $feedDao->searchById($entry->feedId());
			$articles[] = self::summary($entry, $source) + [
				'excerpt' => mb_substr(self::text($entry->content(false)), 0, 350, 'UTF-8'),
			];
		}
		return ['articles' => $articles, 'next_cursor' => $nextCursor];
	}

	private static function articleId(mixed $value): string {
		// FreshRSS stores microsecond entry keys. Preserve them as strings when crossing JSON.
		if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,17}$/D', $value)) {
			throw new InvalidArgumentException('Use the numeric article ID string returned by search.');
		}
		return $value;
	}

	private static function microseconds(mixed $value): int {
		if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
			throw new InvalidArgumentException('Use an RFC 3339 date and time with an explicit timezone.');
		}
		try {
			$date = new DateTimeImmutable($value);
		} catch (\Exception) {
			throw new InvalidArgumentException('Invalid date or time.');
		}
		if (DateTimeImmutable::getLastErrors() !== false || $date->getTimestamp() < 0) {
			throw new InvalidArgumentException('Invalid date or time.');
		}
		return $date->getTimestamp() * 1000000 + (int)$date->format('u');
	}

	private static function feedName(?FreshRSS_Feed $feed): string {
		// FreshRSS's display-name fallback is the subscription URL, which may contain a private token.
		return $feed === null ? '' : (self::text($feed->name(true)) ?: 'Feed ' . $feed->id());
	}

	private static function summary(FreshRSS_Entry $entry, ?FreshRSS_Feed $feed): array {
		$url = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$parts = parse_url($url);
		if (!isset($parts['host'], $parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
			|| !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
			$url = null;
		}
		return [
			'id' => $entry->id(), 'title' => self::text($entry->title()), 'url' => $url,
			'source' => self::feedName($feed), 'feed_id' => $entry->feedId(),
			'published_at' => gmdate(DATE_ATOM, $entry->date(true)),
			'collected_at' => gmdate(DATE_ATOM, $entry->dateAdded(true)),
			'unread' => !$entry->isRead(), 'starred' => (bool)$entry->isFavorite(),
		];
	}

	private static function text(string $html): string {
		$html = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $html) ?? '';
		$html = preg_replace('~</(?:p|div|h[1-6]|li|tr)>|<br\s*/?>~i', "\n", $html) ?? '';
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim(preg_replace('/[^\S\n]+/u', ' ', $text) ?? '');
	}
}
