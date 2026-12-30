#!/usr/bin/env python3
"""Deterministic OpenAI-compatible model provider for OpenCode 2 feasibility experiments.

Not production code. It serves /v1/models and /v1/chat/completions with scripted,
reproducible responses so that runtime and instrumentation behaviour can be observed
without spending money on a real provider.

Usage:
    sim_provider.py --port 8099 --script script.json --log requests.jsonl

Script format (JSON):
{
  "api_key": "sim-key-...",            # optional; when set, a mismatch yields 401
  "models": {
    "<model id>": {
      "turns": [ <turn>, ... ],        # consumed in order per (session) call
      "repeat_last": true              # keep replaying the final turn
    }
  }
}

A <turn> is one of:
  {"text": "hello", "usage": {...}}
  {"tool_calls": [{"name": "bash", "arguments": {...}}], "usage": {...}}
  {"error": {"status": 429, "body": {...}}}
  {"delay": 5.0, "text": "..."}
"""
import argparse, json, re, sys, threading, time, uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

STATE = {}
LOCK = threading.Lock()


def now():
    return int(time.time())


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt, *args):
        pass

    # -- helpers ---------------------------------------------------------
    def _send(self, status, payload, ctype="application/json"):
        body = payload if isinstance(payload, bytes) else json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _record(self, kind, data):
        if not self.server.logpath:
            return
        with LOCK:
            with open(self.server.logpath, "a") as fh:
                fh.write(json.dumps({"t": time.time(), "kind": kind, **data}) + "\n")

    def _auth_ok(self):
        want = self.server.script.get("api_key")
        if not want:
            return True
        got = (self.headers.get("Authorization") or "").removeprefix("Bearer ").strip()
        return got == want

    # -- routes ----------------------------------------------------------
    def do_GET(self):
        if self.path.rstrip("/").endswith("/models"):
            models = [
                {"id": m, "object": "model", "created": now(), "owned_by": "sim"}
                for m in self.server.script.get("models", {})
            ]
            return self._send(200, {"object": "list", "data": models})
        return self._send(404, {"error": {"message": "not found"}})

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length)
        try:
            req = json.loads(raw)
        except Exception:
            return self._send(400, {"error": {"message": "bad json"}})

        model = req.get("model", "")
        self._record("request", {
            "path": self.path,
            "model": model,
            "stream": bool(req.get("stream")),
            "n_messages": len(req.get("messages") or []),
            "tools": [t.get("function", {}).get("name") for t in (req.get("tools") or [])],
            "auth_present": bool(self.headers.get("Authorization")),
            "body": req,
        })

        if not self._auth_ok():
            return self._send(401, {"error": {"message": "invalid api key", "type": "invalid_request_error"}})

        if not self.path.rstrip("/").endswith("/chat/completions"):
            return self._send(404, {"error": {"message": "not found"}})

        turn = self._next_turn(model, req)
        if turn is None:
            turn = {"text": "No scripted turn remaining."}

        if turn.get("delay"):
            time.sleep(float(turn["delay"]))

        if "error" in turn:
            err = turn["error"]
            status = err.get("status", 500)
            headers = err.get("headers") or {}
            body = json.dumps(err.get("body", {"error": {"message": "simulated failure"}})).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            for k, v in headers.items():
                self.send_header(k, str(v))
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            self._record("response", {"model": model, "status": status, "turn": turn})
            return

        if req.get("stream"):
            return self._stream(model, turn)
        return self._complete(model, turn)

    # -- turn selection --------------------------------------------------
    def _next_turn(self, model, req):
        spec = self.server.script.get("models", {}).get(model)
        if not spec:
            return {"text": f"Unknown simulated model {model}."}
        # The call index is derived from how many assistant messages the request
        # already carries, which makes the sequence a pure function of the
        # conversation rather than of server-side state. Concurrent subagents
        # therefore stay deterministic.
        idx = sum(1 for m in (req.get("messages") or []) if m.get("role") == "assistant")
        turns = spec.get("turns", [])
        if idx < len(turns):
            return turns[idx]
        if spec.get("repeat_last") and turns:
            return turns[-1]
        return {"text": spec.get("final", "Done.")}

    # -- response shapes -------------------------------------------------
    def _usage(self, turn):
        u = dict(turn.get("usage") or {})
        u.setdefault("prompt_tokens", 100)
        u.setdefault("completion_tokens", 20)
        u.setdefault("total_tokens", u["prompt_tokens"] + u["completion_tokens"])
        return u

    def _message(self, turn):
        msg = {"role": "assistant", "content": turn.get("text")}
        if turn.get("reasoning"):
            msg["reasoning_content"] = turn["reasoning"]
        calls = turn.get("tool_calls")
        if calls:
            msg["tool_calls"] = [
                {
                    "id": c.get("id") or ("call_" + uuid.uuid4().hex[:20]),
                    "type": "function",
                    "function": {
                        "name": c["name"],
                        "arguments": json.dumps(c.get("arguments", {})),
                    },
                }
                for c in calls
            ]
            msg.setdefault("content", None)
        return msg

    def _complete(self, model, turn):
        msg = self._message(turn)
        payload = {
            "id": "chatcmpl-" + uuid.uuid4().hex[:20],
            "object": "chat.completion",
            "created": now(),
            "model": model,
            "choices": [{
                "index": 0,
                "message": msg,
                "finish_reason": "tool_calls" if msg.get("tool_calls") else "stop",
            }],
            "usage": self._usage(turn),
        }
        self._record("response", {"model": model, "status": 200, "streamed": False, "payload": payload})
        self._send(200, payload)

    def _stream(self, model, turn):
        msg = self._message(turn)
        cid = "chatcmpl-" + uuid.uuid4().hex[:20]
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.send_header("Cache-Control", "no-cache")
        self.send_header("Connection", "keep-alive")
        self.end_headers()

        def chunk(delta, finish=None, usage=None):
            payload = {
                "id": cid, "object": "chat.completion.chunk", "created": now(), "model": model,
                "choices": [{"index": 0, "delta": delta, "finish_reason": finish}],
            }
            if usage is not None:
                payload["usage"] = usage
            self.wfile.write(b"data: " + json.dumps(payload).encode() + b"\n\n")
            self.wfile.flush()

        chunk({"role": "assistant"})
        if msg.get("reasoning_content"):
            chunk({"reasoning_content": msg["reasoning_content"]})
        if msg.get("content"):
            for piece in re.findall(r".{1,24}", msg["content"], re.S):
                chunk({"content": piece})
                if turn.get("token_delay"):
                    time.sleep(float(turn["token_delay"]))
        if msg.get("tool_calls"):
            for i, call in enumerate(msg["tool_calls"]):
                chunk({"tool_calls": [{
                    "index": i, "id": call["id"], "type": "function",
                    "function": {"name": call["function"]["name"], "arguments": ""},
                }]})
                chunk({"tool_calls": [{
                    "index": i,
                    "function": {"arguments": call["function"]["arguments"]},
                }]})
        chunk({}, finish="tool_calls" if msg.get("tool_calls") else "stop", usage=self._usage(turn))
        self.wfile.write(b"data: [DONE]\n\n")
        self.wfile.flush()
        self._record("response", {"model": model, "status": 200, "streamed": True, "message": msg})


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=8099)
    ap.add_argument("--host", default="0.0.0.0")
    ap.add_argument("--script", required=True)
    ap.add_argument("--log", default=None)
    args = ap.parse_args()

    srv = ThreadingHTTPServer((args.host, args.port), Handler)
    srv.script = json.load(open(args.script))
    srv.logpath = args.log
    srv.daemon_threads = True
    print(f"sim provider on http://{args.host}:{args.port}/v1", flush=True)
    srv.serve_forever()


if __name__ == "__main__":
    main()
