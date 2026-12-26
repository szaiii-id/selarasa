package bridge

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

type fakeWriter struct {
	mu      sync.Mutex
	calls   []fakeCall
	failErr error
}

type fakeCall struct {
	target Target
	data   []byte
}

func (f *fakeWriter) Write(_ context.Context, target Target, data []byte) error {
	f.mu.Lock()
	defer f.mu.Unlock()

	f.calls = append(f.calls, fakeCall{target: target, data: append([]byte(nil), data...)})
	if f.failErr != nil {
		return f.failErr
	}

	return nil
}

func (f *fakeWriter) count() int {
	f.mu.Lock()
	defer f.mu.Unlock()

	return len(f.calls)
}

func (f *fakeWriter) last() fakeCall {
	f.mu.Lock()
	defer f.mu.Unlock()

	return f.calls[len(f.calls)-1]
}

func newTestServer(t *testing.T, writer PrinterWriter, policy *SecurityPolicy, mock *MockRegistry) (*Server, *httptest.Server) {
	t.Helper()

	if policy == nil {
		policy = NewSecurityPolicy(false, false)
	}

	server, err := NewServer(Config{
		Token:          "secret-token",
		AllowedOrigins: []string{"http://localhost:5173", "http://selarasa:5173"},
		Policy:         policy,
		Writer:         writer,
		Mock:           mock,
		Logger:         log.New(io.Discard, "", 0),
	})
	if err != nil {
		t.Fatalf("new server: %v", err)
	}

	return server, httptest.NewServer(server)
}

func doRequest(t *testing.T, method, url string, body []byte, headers map[string]string) (*http.Response, map[string]any) {
	t.Helper()

	req, err := http.NewRequest(method, url, bytes.NewReader(body))
	if err != nil {
		t.Fatalf("new request: %v", err)
	}
	for key, value := range headers {
		req.Header.Set(key, value)
	}

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	defer resp.Body.Close()

	raw, _ := io.ReadAll(resp.Body)
	payload := map[string]any{}
	_ = json.Unmarshal(raw, &payload)

	return resp, payload
}

func validPrintHeaders() map[string]string {
	return map[string]string{
		"X-Bridge-Token":       "secret-token",
		"X-Job-Id":             "job-1",
		"X-Printer-Connection": "network",
		"X-Printer-Host":       "192.168.1.50",
		"X-Printer-Port":       "9100",
	}
}

func TestHealthAndCORSPrivateNetworkPreflight(t *testing.T) {
	writer := &fakeWriter{}
	_, ts := newTestServer(t, writer, nil, nil)
	defer ts.Close()

	resp, payload := doRequest(t, http.MethodGet, ts.URL+"/health", nil, nil)
	if resp.StatusCode != http.StatusOK || payload["service"] != ServiceName {
		t.Fatalf("unexpected health response: status=%d payload=%v", resp.StatusCode, payload)
	}

	headers := map[string]string{
		"Origin":                                 "http://localhost:5173",
		"Access-Control-Request-Method":          "POST",
		"Access-Control-Request-Headers":         "content-type,x-bridge-token,x-job-id",
		"Access-Control-Request-Private-Network": "true",
	}
	resp, _ = doRequest(t, http.MethodOptions, ts.URL+"/print", nil, headers)
	if resp.StatusCode != http.StatusNoContent {
		t.Fatalf("preflight status=%d want 204", resp.StatusCode)
	}
	if got := resp.Header.Get("Access-Control-Allow-Origin"); got != "http://localhost:5173" {
		t.Fatalf("ACAO=%q", got)
	}
	if got := resp.Header.Get("Access-Control-Allow-Private-Network"); got != "true" {
		t.Fatalf("PNA header=%q", got)
	}
	if !strings.Contains(resp.Header.Get("Access-Control-Allow-Headers"), "X-Bridge-Token") {
		t.Fatalf("allow headers missing token: %q", resp.Header.Get("Access-Control-Allow-Headers"))
	}

	resp, _ = doRequest(t, http.MethodOptions, ts.URL+"/print", nil, map[string]string{
		"Origin":                        "https://evil.example",
		"Access-Control-Request-Method": "POST",
	})
	if resp.StatusCode != http.StatusForbidden {
		t.Fatalf("disallowed origin preflight status=%d want 403", resp.StatusCode)
	}

	resp, _ = doRequest(t, http.MethodPost, ts.URL+"/print", []byte("x"), map[string]string{
		"Origin":         "https://evil.example",
		"X-Bridge-Token": "secret-token",
		"X-Job-Id":       "job-1",
	})
	if resp.StatusCode != http.StatusForbidden {
		t.Fatalf("disallowed origin request status=%d want 403", resp.StatusCode)
	}
}

func TestPrintRequiresTokenAndValidJobID(t *testing.T) {
	writer := &fakeWriter{}
	_, ts := newTestServer(t, writer, nil, nil)
	defer ts.Close()

	headers := validPrintHeaders()
	headers["X-Bridge-Token"] = "wrong"
	resp, payload := doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusUnauthorized || payload["code"] != "unauthorized" {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}

	headers = validPrintHeaders()
	headers["X-Job-Id"] = "bad job id/with spaces"
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusBadRequest || payload["code"] != "invalid_job_id" {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}
	if writer.count() != 0 {
		t.Fatal("writer must not be called for rejected requests")
	}
}

func TestPrintValidatesSizeSecurityAndDeduplicates(t *testing.T) {
	writer := &fakeWriter{}
	_, ts := newTestServer(t, writer, nil, nil)
	defer ts.Close()

	tooBig := bytes.Repeat([]byte("A"), MaxBodyBytes+1)
	headers := validPrintHeaders()
	headers["X-Job-Id"] = "too-big"
	resp, payload := doRequest(t, http.MethodPost, ts.URL+"/print", tooBig, headers)
	if resp.StatusCode != http.StatusRequestEntityTooLarge || payload["code"] != "payload_too_large" {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}

	headers = validPrintHeaders()
	headers["X-Job-Id"] = "loopback-denied"
	headers["X-Printer-Host"] = "127.0.0.1"
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusForbidden || payload["code"] != "forbidden_target" {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}

	headers = validPrintHeaders()
	headers["X-Job-Id"] = "public-denied"
	headers["X-Printer-Host"] = "8.8.8.8"
	resp, _ = doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusForbidden {
		t.Fatalf("public host status=%d", resp.StatusCode)
	}

	if writer.count() != 0 {
		t.Fatal("writer must not be called for rejected requests")
	}

	headers = validPrintHeaders()
	payloadBytes := bytes.Repeat([]byte("B"), MaxBodyBytes)
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", payloadBytes, headers)
	if resp.StatusCode != http.StatusOK || payload["deduplicated"] != false {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}
	if writer.count() != 1 || len(writer.last().data) != MaxBodyBytes {
		t.Fatalf("writer calls=%d", writer.count())
	}
	if writer.last().target.String() != "tcp:192.168.1.50:9100" {
		t.Fatalf("target=%s", writer.last().target.String())
	}

	// Replaying the same job id returns the cached outcome without printing again.
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", payloadBytes, headers)
	if resp.StatusCode != http.StatusOK || payload["deduplicated"] != true {
		t.Fatalf("replay status=%d payload=%v", resp.StatusCode, payload)
	}
	if writer.count() != 1 {
		t.Fatalf("dedupe failed, writer calls=%d", writer.count())
	}
}

func TestPrinterFailureIsNotDeduplicated(t *testing.T) {
	writer := &fakeWriter{failErr: errors.New("connection refused")}
	_, ts := newTestServer(t, writer, nil, nil)
	defer ts.Close()

	headers := validPrintHeaders()
	resp, payload := doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusBadGateway || payload["code"] != "printer_error" {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}

	writer.mu.Lock()
	writer.failErr = nil
	writer.mu.Unlock()

	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", []byte("hello"), headers)
	if resp.StatusCode != http.StatusOK || payload["deduplicated"] != false {
		t.Fatalf("retry status=%d payload=%v", resp.StatusCode, payload)
	}
	if writer.count() != 2 {
		t.Fatalf("expected 2 attempts, got %d", writer.count())
	}
}

func TestUSBTargetAndWriter(t *testing.T) {
	tempDir := t.TempDir()
	path := filepath.Join(tempDir, "usb-printer")
	if err := os.WriteFile(path, nil, 0o644); err != nil {
		t.Fatal(err)
	}

	writer := &fakeWriter{}
	_, ts := newTestServer(t, writer, NewSecurityPolicy(false, true), nil)
	defer ts.Close()

	headers := validPrintHeaders()
	delete(headers, "X-Printer-Host")
	delete(headers, "X-Printer-Port")
	headers["X-Job-Id"] = "usb-job"
	headers["X-Printer-Connection"] = "usb"
	headers["X-Printer-Usb-Path"] = path

	resp, payload := doRequest(t, http.MethodPost, ts.URL+"/print", []byte("usb-data"), headers)
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}
	if writer.last().target.Connection != "usb" || writer.last().target.USBPath != path {
		t.Fatalf("target=%+v", writer.last().target)
	}

	systemWriter := NewSystemWriter(2 * time.Second)
	if err := systemWriter.Write(context.Background(), Target{Connection: "usb", USBPath: path}, []byte("RAW-ESCPOS")); err != nil {
		t.Fatalf("usb write failed: %v", err)
	}
	content, err := os.ReadFile(path)
	if err != nil || string(content) != "RAW-ESCPOS" {
		t.Fatalf("file content=%q err=%v", string(content), err)
	}
}

func freePort(t *testing.T) int {
	t.Helper()

	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("listen ephemeral: %v", err)
	}
	port := ln.Addr().(*net.TCPAddr).Port
	_ = ln.Close()

	return port
}

func TestMockPrinterReceivesDecodedJobAndSupportsFaults(t *testing.T) {
	port := freePort(t)
	mock, err := NewMockRegistry("127.0.0.1", []int{port}, nil)
	if err != nil {
		t.Fatalf("mock registry: %v", err)
	}
	defer mock.Close()

	_, ts := newTestServer(t, NewSystemWriter(2*time.Second), NewSecurityPolicy(true, false), mock)
	defer ts.Close()

	headers := map[string]string{
		"X-Bridge-Token":       "secret-token",
		"X-Job-Id":             "mock-job-1",
		"X-Printer-Connection": "network",
		"X-Printer-Host":       "127.0.0.1",
		"X-Printer-Port":       strconv.Itoa(port),
	}
	raw := []byte("\x1b@\x1ba\x01STRUK TEST\x1ba\x00\n\x1bp\x00\x19\xfa\x1bd\x03\x1dV\x00")

	resp, payload := doRequest(t, http.MethodPost, ts.URL+"/print", raw, headers)
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("status=%d payload=%v", resp.StatusCode, payload)
	}

	var snapshot MockPrinterSnapshot
	deadline := time.Now().Add(2 * time.Second)
	for time.Now().Before(deadline) {
		printer, _ := mock.Get(port)
		snapshot = printer.Snapshot()
		if len(snapshot.Jobs) == 1 {
			break
		}
		time.Sleep(10 * time.Millisecond)
	}
	if len(snapshot.Jobs) != 1 {
		t.Fatalf("mock printer did not record job: %+v", snapshot)
	}
	receipt := snapshot.Jobs[0].Receipt
	if !receipt.Init || !receipt.Cut || !receipt.DrawerPulse {
		t.Fatalf("decoder flags missing: %+v", receipt)
	}
	if !strings.Contains(receipt.Text, "STRUK TEST") {
		t.Fatalf("decoded text missing: %q", receipt.Text)
	}

	// GET mock control endpoint also requires token.
	resp, _ = doRequest(t, http.MethodGet, ts.URL+"/mock/printers", nil, nil)
	if resp.StatusCode != http.StatusUnauthorized {
		t.Fatalf("mock control status=%d want 401", resp.StatusCode)
	}

	resp, payload = doRequest(t, http.MethodGet, ts.URL+"/mock/printers", nil, map[string]string{"X-Bridge-Token": "secret-token"})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("mock list status=%d payload=%v", resp.StatusCode, payload)
	}

	// Force the mock printer offline via the control API.
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/mock/printers/"+strconv.Itoa(port)+"/fault", []byte(`{"fault":"offline"}`), map[string]string{
		"X-Bridge-Token": "secret-token",
		"Content-Type":   "application/json",
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("set fault status=%d payload=%v", resp.StatusCode, payload)
	}

	headers["X-Job-Id"] = "mock-job-2"
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", raw, headers)
	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("offline print status=%d payload=%v", resp.StatusCode, payload)
	}

	resp, _ = doRequest(t, http.MethodPost, ts.URL+"/mock/printers/"+strconv.Itoa(port)+"/fault", []byte(`{"fault":"none"}`), map[string]string{
		"X-Bridge-Token": "secret-token",
		"Content-Type":   "application/json",
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("clear fault status=%d", resp.StatusCode)
	}

	headers["X-Job-Id"] = "mock-job-3"
	resp, payload = doRequest(t, http.MethodPost, ts.URL+"/print", raw, headers)
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("online print status=%d payload=%v", resp.StatusCode, payload)
	}
}

func TestMockFaultParsing(t *testing.T) {
	faults, err := ParseMockFaults("9102=offline, 9103=paper_out")
	if err != nil {
		t.Fatalf("parse faults: %v", err)
	}
	if faults[9102] != MockFaultOffline || faults[9103] != MockFaultPaperOut {
		t.Fatalf("unexpected faults: %+v", faults)
	}
	if _, err := ParseMockFaults("9102=broken"); err == nil {
		t.Fatal("expected invalid fault error")
	}
	ports, err := ParsePortList("9101,9102,9103")
	if err != nil || len(ports) != 3 {
		t.Fatalf("parse ports: %v %v", ports, err)
	}
}
