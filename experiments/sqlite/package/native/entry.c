#include "sqlite3.h"
#include <stdint.h>
#include <string.h>
#include <unistd.h>

// One synchronous call on a private stack. The first Pep argument is in rdi.
// The ELF writer supplies the stack, ending at 0x28800000.
asm(".section .entry,\"ax\"\n"
    ".global entry\nentry:\n"
    "push %rbx\nmov %rsp,%rbx\nmov $0x28800000,%esp\n"
    "call dispatch\nmov %rbx,%rsp\npop %rbx\nret\n.previous");

// Borrowed only for the call. Pep strings and lists have two header words.
// A mysql.Value has its tag first. Null has no second word.
typedef struct { long reserved, n; char data[]; } Text;
typedef struct { long reserved, n; void *items[]; } List;
typedef struct { long tag; union { long i; double f; Text *text; List *list; }; } Value;
typedef struct {
    long op, key, timeout;
    Text *path, *sql;
    List *values;
} Request;

// No pointers into SQLite leave here. The adapter copies each cell before
// returning to the program. Zero length is distinct from SQL NULL.
typedef struct Cell { struct Cell *next; long size; char bytes[]; } Cell;
typedef struct {
    long code, changed, id, columns, rows;
    Cell *first;
    char problem[512];
} Reply;
static Reply reply;
static Cell **tail;
static size_t used;
static _Alignas(8) char result[16<<20], heap[32<<20];
static sqlite3 *db;
static sqlite3_stmt *cursor;
static long cursorKey;
static int initialized, pid, internal;
static long generation, key, transaction;
static char path[512];

enum { OPEN, CLOSE, EXEC, RUN, QUERY, ONE, BEGIN, COMMIT, ROLLBACK, STATS, EACH, NEXT, FINISH };

static int issue(int code, const char *s) {
    sqlite3_snprintf(sizeof reply.problem,reply.problem,"%s",s);
    return code;
}
static int cell(const void *p, int n, int isNull) {
    size_t size=(sizeof(Cell)+n+7)&~(size_t)7;
    if (size > sizeof result-used)
        return issue(SQLITE_TOOBIG,"Read fewer rows with LIMIT (16 MiB result buffer).");
    Cell *c=(Cell *)(result+used);
    used+=size;
    c->size=isNull ? -1 : n;
    c->next=NULL;
    if (n) memcpy(c->bytes,p,n);
    *tail=c;
    tail=&c->next;
    return SQLITE_OK;
}
static int row(sqlite3_stmt *s, int header) {
    for (int i=0; i<reply.columns; i++) {
        int n, isNull=0;
        const void *p;
        char number[64];
        if (header) {
            p=sqlite3_column_name(s,i);
            if (!p) return SQLITE_NOMEM;
            n=strlen(p);
        } else {
            int t=sqlite3_column_type(s,i);
            isNull=t==SQLITE_NULL;
            if (t==SQLITE_FLOAT) {
                sqlite3_snprintf(sizeof number,number,"%!.17g",sqlite3_column_double(s,i));
                p=number;
                n=strlen(p);
            } else {
                p=t==SQLITE_BLOB ? sqlite3_column_blob(s,i) : sqlite3_column_text(s,i);
                n=sqlite3_column_bytes(s,i);
                if (!p && !isNull && (t!=SQLITE_BLOB || sqlite3_errcode(db)==SQLITE_NOMEM))
                    return SQLITE_NOMEM;
            }
        }
        int rc=cell(p,n,isNull);
        if (rc) return rc;
    }
    reply.rows++;
    return SQLITE_OK;
}
static int bindAll(sqlite3_stmt *s, List *list, int keep) {
    // A cursor may outlive this call. Never keep pointers into Pep memory.
    sqlite3_destructor_type lifetime=keep ? SQLITE_TRANSIENT : SQLITE_STATIC;
    if (list->n!=sqlite3_bind_parameter_count(s))
        return issue(SQLITE_RANGE,"Supply one parameter per SQL placeholder.");
    for (int i=1; i<=list->n; i++) {
        Value *v=list->items[i-1];
        int rc;
        switch (v->tag) {
        case 0: rc=sqlite3_bind_null(s,i); break;
        case 1: case 3: rc=sqlite3_bind_int64(s,i,v->i); break;
        case 2: rc=sqlite3_bind_double(s,i,v->f); break;
        case 4: rc=sqlite3_bind_text64(s,i,v->text->data,v->text->n,lifetime,SQLITE_UTF8); break;
        case 8:
            // sqlite.bytes wraps the bytes in a singleton mysql.Value.Texts.
            if (v->list->n==1) {
                Text *b=v->list->items[0];
                rc=sqlite3_bind_blob64(s,i,b->data,b->n,lifetime);
                break;
            }
            // fall through
        default: return issue(SQLITE_MISMATCH,"Bind a scalar, none or sqlite.bytes(data).");
        }
        if (rc) return rc;
    }
    return SQLITE_OK;
}

// Keep transaction control and the connection settings with the adapter.
static int authorize(void *unused,int op,const char *a,const char *b,const char *c,const char *d) {
    if (internal) return SQLITE_OK;
    if (op==SQLITE_TRANSACTION || op==SQLITE_SAVEPOINT || op==SQLITE_ATTACH ||
        op==SQLITE_DETACH || (op==SQLITE_PRAGMA && b)) return SQLITE_DENY;
    return SQLITE_OK;
}
static int control(const char *sql) {
    internal=1;
    int rc=sqlite3_exec(db,sql,NULL,NULL,NULL);
    internal=0;
    return rc;
}
static int statement(Request *r) {
    Text *sql=r->sql;
    if (sql->n>1048576 || memchr(sql->data,0,sql->n))
        return issue(SQLITE_ERROR,"Use SQL of at most 1 MiB without NUL.");
    const char *end;
    sqlite3_stmt *s=NULL;
    int rc=sqlite3_prepare_v2(db,sql->data,sql->n,&s,&end);
    if (rc) return rc;
    while (end<sql->data+sql->n && strchr(" \r\n\t",*end)) end++;
    int query=r->op==QUERY || r->op==ONE || r->op==EACH;
    if (!s || end!=sql->data+sql->n) {
        rc=issue(SQLITE_ERROR,"Give one statement at a time.");
    } else if (query!=(sqlite3_column_count(s)>0)) {
        rc=issue(SQLITE_ERROR,"Use query or one for rows and run or exec for writes.");
    } else if (r->op==EACH && !sqlite3_stmt_readonly(s)) {
        rc=issue(SQLITE_ERROR,"Use a read-only statement for each.");
    } else if (!(rc=bindAll(s,r->values,r->op==EACH))) {
        if (r->op==EACH) {
            cursor=s;
            reply.id=cursorKey=++generation;
            return SQLITE_OK;
        }
        sqlite3_int64 before=sqlite3_total_changes64(db);
        rc=sqlite3_step(s);
        if (query && (rc==SQLITE_ROW || rc==SQLITE_DONE)) {
            // A schema change may have caused automatic reprepare on step.
            reply.columns=sqlite3_column_count(s);
            int err=row(s,1);
            if (err) rc=err;
        }
        while (rc==SQLITE_ROW) {
            if ((rc=row(s,0))!=SQLITE_OK || r->op==ONE) break;
            rc=sqlite3_step(s);
        }
        if (rc==SQLITE_DONE) rc=SQLITE_OK;
        if (sqlite3_total_changes64(db)!=before) reply.changed=sqlite3_changes64(db);
        reply.id=sqlite3_last_insert_rowid(db);
    }
    int ended=sqlite3_finalize(s);
    return rc ? rc : ended;
}

static int openFile(Request *r) {
    if (r->timeout<0 || r->timeout>60000 || !r->path->n || r->path->n>=sizeof path ||
        memchr(r->path->data,0,r->path->n))
        return issue(SQLITE_ERROR,"Use a local path of 1 to 511 bytes and a timeout of 0 to 60000 ms.");
    if (db) {
        if (transaction || strlen(path)!=r->path->n || memcmp(path,r->path->data,r->path->n))
            return issue(SQLITE_BUSY,"Finish the transaction and close the previous database first.");
        reply.id=key;
        return sqlite3_busy_timeout(db,r->timeout);
    }
    memcpy(path,r->path->data,r->path->n);
    path[r->path->n]=0;
    int rc=sqlite3_open_v2(path,&db,SQLITE_OPEN_READWRITE|SQLITE_OPEN_CREATE,"unix");
    if (!rc) rc=sqlite3_extended_result_codes(db,1);
    if (!rc) rc=sqlite3_busy_timeout(db,r->timeout);
    if (!rc) rc=sqlite3_db_config(db,SQLITE_DBCONFIG_DEFENSIVE,1,NULL);
    if (!rc) rc=sqlite3_db_config(db,SQLITE_DBCONFIG_TRUSTED_SCHEMA,0,NULL);
    if (!rc) rc=control("PRAGMA foreign_keys=ON; PRAGMA synchronous=FULL");
    sqlite3_stmt *s=NULL;
    if (!rc) rc=sqlite3_prepare_v2(db,"PRAGMA journal_mode=WAL",-1,&s,NULL);
    if (!rc) {
        rc=sqlite3_step(s);
        if (rc==SQLITE_ROW) {
            const unsigned char *mode=sqlite3_column_text(s,0);
            rc=mode && !strcmp((const char *)mode,"wal") ? SQLITE_OK :
                issue(SQLITE_CANTOPEN,"Choose a writable local file that supports WAL.");
        }
    }
    int ended=sqlite3_finalize(s);
    if (!rc) rc=ended;
    if (!rc) rc=sqlite3_set_authorizer(db,authorize,NULL);
    if (rc) {
        if (!reply.problem[0]) issue(rc,sqlite3_errmsg(db));
        sqlite3_close(db);
        db=NULL;
    } else {
        pid=getpid();
        reply.id=key=++generation;
    }
    return rc;
}
static int execute(Request *r) {
    if (!initialized) {
        int rc=sqlite3_config(SQLITE_CONFIG_HEAP,heap,(int)sizeof heap,64);
        if (!rc) rc=sqlite3_initialize();
        if (rc) return rc;
        initialized=1;
    }
    if (db && getpid()!=pid)
        return issue(SQLITE_MISUSE,"Close SQLite before starting workers. Open it inside the handler.");
    // Keep the connection exclusively until the visitor returns or fails.
    // Only the generation number crosses calls. It never becomes an address.
    if (cursor) {
        if (r->key!=cursorKey || (r->op!=NEXT && r->op!=FINISH))
            return issue(SQLITE_BUSY,"Finish each before using the connection again.");
        if (r->op==FINISH) {
            int rc=sqlite3_finalize(cursor);
            cursor=NULL;
            return rc;
        }
        int rc=sqlite3_step(cursor);
        if (rc==SQLITE_DONE) return SQLITE_OK;
        if (rc!=SQLITE_ROW) return rc;
        reply.columns=sqlite3_column_count(cursor);
        rc=row(cursor,1);
        return rc ? rc : row(cursor,0);
    }
    if (r->op==OPEN) return openFile(r);
    if (!db || r->key!=(transaction ? transaction : key))
        return issue(SQLITE_BUSY,"Use the current database or the handle passed to the transaction.");
    switch (r->op) {
    case CLOSE:
        if (transaction) return issue(SQLITE_BUSY,"End the transaction before closing.");
        if (sqlite3_close(db)) return SQLITE_BUSY;
        db=NULL;
        return SQLITE_OK;
    case EXEC: case RUN: case QUERY: case ONE: case EACH: return statement(r);
    case BEGIN:
        if (transaction) return issue(SQLITE_BUSY,"Finish the current transaction first.");
        {
            int rc=control("BEGIN IMMEDIATE");
            if (!rc) reply.id=transaction=++generation;
            return rc;
        }
    case COMMIT: case ROLLBACK:
        if (!transaction) return issue(SQLITE_MISUSE,"Begin a transaction first.");
        return control(r->op==COMMIT ? "COMMIT" : "ROLLBACK");
    case STATS:
        reply.changed=sqlite3_memory_used();
        reply.id=sqlite3_memory_highwater(0);
        return SQLITE_OK;
    default: return SQLITE_MISUSE;
    }
}
Reply *dispatch(Request *r) {
    memset(&reply,0,sizeof reply);
    tail=&reply.first;
    used=0;
    int rc=execute(r);
    if (transaction && sqlite3_get_autocommit(db)) transaction=0;
    if (rc) {
        reply.code=rc;
        reply.rows=0;
        if (!reply.problem[0])
            issue(rc,db && sqlite3_errcode(db)==rc ? sqlite3_errmsg(db) : sqlite3_errstr(rc));
    }
    return &reply;
}
