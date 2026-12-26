package bridge

import (
	"testing"
	"time"
)

func TestDedupeCacheTTLAndReplay(t *testing.T) {
	now := time.Date(2026, 12, 26, 10, 0, 0, 0, time.UTC)
	cache := NewDedupeCache(2, 5*time.Minute)
	cache.SetClock(func() time.Time { return now })

	entry := DedupeEntry{JobID: "job-1", Bytes: 10, Target: "tcp:192.168.1.50:9100"}
	cache.Put(entry)

	got, ok := cache.Get("job-1")
	if !ok || got.Bytes != 10 {
		t.Fatalf("expected cached entry, got ok=%v entry=%+v", ok, got)
	}

	now = now.Add(4*time.Minute + 59*time.Second)
	if _, ok := cache.Get("job-1"); !ok {
		t.Fatal("entry should still be inside TTL")
	}

	now = now.Add(2 * time.Second)
	if _, ok := cache.Get("job-1"); ok {
		t.Fatal("entry should expire after TTL")
	}
	if cache.Len() != 0 {
		t.Fatalf("expired entry should be evicted, len=%d", cache.Len())
	}
}

func TestDedupeCacheEvictsLeastRecentlyUsed(t *testing.T) {
	now := time.Date(2026, 12, 26, 10, 0, 0, 0, time.UTC)
	cache := NewDedupeCache(2, time.Minute)
	cache.SetClock(func() time.Time { return now })

	cache.Put(DedupeEntry{JobID: "a", Bytes: 1})
	cache.Put(DedupeEntry{JobID: "b", Bytes: 2})

	// Touch a so b becomes the least recently used entry.
	if _, ok := cache.Get("a"); !ok {
		t.Fatal("a should exist")
	}
	cache.Put(DedupeEntry{JobID: "c", Bytes: 3})

	if _, ok := cache.Get("b"); ok {
		t.Fatal("b should have been evicted")
	}
	if _, ok := cache.Get("a"); !ok {
		t.Fatal("a should still exist")
	}
	if _, ok := cache.Get("c"); !ok {
		t.Fatal("c should exist")
	}
	if cache.Len() != 2 {
		t.Fatalf("capacity not enforced: len=%d", cache.Len())
	}
}
