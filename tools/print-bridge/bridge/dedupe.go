package bridge

import (
	"container/list"
	"sync"
	"time"
)

// DedupeEntry is the cached outcome of a successful print job.
type DedupeEntry struct {
	JobID    string
	Bytes    int
	Target   string
	StoredAt time.Time
}

type dedupeItem struct {
	key   string
	entry DedupeEntry
}

// DedupeCache is a bounded TTL cache of recently printed job ids. It prevents
// a browser retry (or double click) from printing the same receipt twice while
// the POS retries after a lost HTTP response.
type DedupeCache struct {
	mu       sync.Mutex
	capacity int
	ttl      time.Duration
	now      func() time.Time
	order    *list.List
	items    map[string]*list.Element
}

// NewDedupeCache creates a cache with the given capacity and TTL. A capacity
// <= 0 falls back to 1024 and a TTL <= 0 falls back to 5 minutes.
func NewDedupeCache(capacity int, ttl time.Duration) *DedupeCache {
	if capacity <= 0 {
		capacity = 1024
	}
	if ttl <= 0 {
		ttl = 5 * time.Minute
	}

	return &DedupeCache{
		capacity: capacity,
		ttl:      ttl,
		now:      time.Now,
		order:    list.New(),
		items:    make(map[string]*list.Element),
	}
}

// SetClock replaces the clock. It exists for tests.
func (c *DedupeCache) SetClock(now func() time.Time) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.now = now
}

// Get returns a cached successful result when the job id is still inside the
// TTL window. Expired entries are evicted lazily.
func (c *DedupeCache) Get(jobID string) (DedupeEntry, bool) {
	c.mu.Lock()
	defer c.mu.Unlock()

	el, ok := c.items[jobID]
	if !ok {
		return DedupeEntry{}, false
	}

	item := el.Value.(*dedupeItem)
	if c.now().Sub(item.entry.StoredAt) >= c.ttl {
		c.order.Remove(el)
		delete(c.items, jobID)
		return DedupeEntry{}, false
	}

	c.order.MoveToFront(el)

	return item.entry, true
}

// Put stores a successful result, refreshing the job id when it already exists
// and evicting the least recently used entry beyond capacity.
func (c *DedupeCache) Put(entry DedupeEntry) {
	c.mu.Lock()
	defer c.mu.Unlock()

	if entry.StoredAt.IsZero() {
		entry.StoredAt = c.now()
	}

	if el, ok := c.items[entry.JobID]; ok {
		item := el.Value.(*dedupeItem)
		item.entry = entry
		c.order.MoveToFront(el)
		return
	}

	el := c.order.PushFront(&dedupeItem{key: entry.JobID, entry: entry})
	c.items[entry.JobID] = el

	for c.order.Len() > c.capacity {
		oldest := c.order.Back()
		if oldest == nil {
			break
		}

		item := oldest.Value.(*dedupeItem)
		c.order.Remove(oldest)
		delete(c.items, item.key)
	}
}

// Len reports the current number of cached entries.
func (c *DedupeCache) Len() int {
	c.mu.Lock()
	defer c.mu.Unlock()

	return c.order.Len()
}
