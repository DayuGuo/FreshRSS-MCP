"""Search and fetch regressions exercised through the installation's actual MCP endpoint."""

import json


# Three adjacent microsecond keys including a whole-second boundary, well beyond 32-bit int.
FIRST = 946684799999999


def reader_rows():
    for feed_id, priority in ((61, 10), (62, -5), (63, -10)):
        yield "INSERT INTO feed(id,category,url,name,priority) VALUES(?,1,?,?,?)", (
            feed_id, f"https://example.org/visibility/{feed_id}", f"Visibility {feed_id}", priority,
        )
        yield """INSERT INTO entry(id,guid,id_feed,title,content,link,date,is_read,is_favorite)
                 VALUES(?,?,?,?,REPLACE(HEX(ZEROBLOB(18001)),'00','读'),?,946684800,0,1)""", (
            FIRST + feed_id - 61, f"starred-{feed_id}", feed_id, f"starred {feed_id}",
            f"https://example.org/starred/{feed_id}",
        )


def reader_checks(call):
    def read(name, args):
        result = call(name, args)
        assert not result.get("isError"), result
        return json.loads(result["content"][0]["text"])

    def search(**args):
        return read("search", args)

    def ids(page):
        return [article["id"] for article in page["articles"]]

    visible, feed_only, hidden = (str(FIRST + offset) for offset in range(3))
    assert ids(search(starred_only=True)) == [hidden, feed_only, visible]
    assert ids(search(query="f:62")) == [feed_only]
    assert ids(search(query="f:63")) == [hidden]
    assert ids(search(query="starred")) == [visible]
    assert ids(search(feed_id=63, starred_only=True)) == [hidden]

    first_page = search(starred_only=True, limit=1)
    assert ids(first_page) == [hidden] and first_page["next_cursor"] == feed_only
    second_page = search(starred_only=True, cursor=first_page["next_cursor"])
    assert ids(second_page) == [feed_only, visible] and second_page["next_cursor"] is None

    bounds = {"starred_only": True, "since": "1999-12-31T19:00:00-05:00", "until": "2000-01-01T00:00:00.000001Z"}
    assert ids(search(**bounds)) == [feed_only]
    assert ids(search(**bounds, cursor=visible)) == []
    assert ids(search(starred_only=True, until="2000-01-01T00:00:00Z")) == [visible]
    assert ids(search(starred_only=True, since="2070-01-01T00:00:00Z")) == []

    body = read("fetch", {"id": hidden})
    assert body["text"] == "读" * 18000 and body["truncated"] is True
    assert first_page["articles"][0]["excerpt"] == "读" * 350
