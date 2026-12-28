using Microsoft.Data.Sqlite;
using System.Text.Json;
using System.Security.Cryptography;
using System.Text;

namespace StreamControl.Agent;
// One versioned document in SQLite: applying a snapshot and saving the journal
// are atomic. Every action is committed as running before OBS is touched.
internal sealed class ScheduleStore : IDisposable
{
    private readonly SqliteConnection _db;
    internal ScheduleStore(string path)
    {
        var builder=new SqliteConnectionStringBuilder{DataSource=path,Mode=SqliteOpenMode.ReadWriteCreate,Pooling=false,DefaultTimeout=3};
        _db=new SqliteConnection(builder.ToString());
        try{
            _db.Open();
            using var cmd=_db.CreateCommand();
            cmd.CommandText="PRAGMA journal_mode=DELETE; PRAGMA synchronous=FULL; CREATE TABLE IF NOT EXISTS schedule_v1(id INTEGER PRIMARY KEY CHECK(id=1),document TEXT NOT NULL);";
            cmd.ExecuteNonQuery();
        }catch{_db.Dispose();throw;}
    }
    internal static ScheduleStore ForAgent(string server,string agentId)
    {
        string folder=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
        Directory.CreateDirectory(folder);
        string suffix=Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(server+"|"+agentId))).ToLowerInvariant()[..32];
        return new(Path.Combine(folder,"scheduler-"+suffix+".sqlite"));
    }
    internal ScheduleState Load()
    {
        using var cmd=_db.CreateCommand();cmd.CommandText="SELECT document FROM schedule_v1 WHERE id=1";
        if(cmd.ExecuteScalar() is not string json)return new();
        if(json.Length>10_000_000)throw new InvalidDataException("Cache palinsesto troppo grande.");
        var state=JsonSerializer.Deserialize<ScheduleState>(json)??throw new InvalidDataException("Cache palinsesto non valida.");
        if(!OverrideRules.Hex(state.OverrideToken)||state.Override is {} o&&(!OverrideRules.Valid(o)||!state.Plan.Any(o.Matches))||!state.Plan.All(ScheduleRules.Valid)||!state.Waiting.All(ScheduleRules.Valid)||state.Waiting.Any(e=>e.Canceled)||
            state.Plan.Concat(state.Waiting).Select(e=>e.Id).Distinct().Count()!=state.Plan.Length+state.Waiting.Length)
            throw new InvalidDataException("Cache palinsesto non valida.");
        return state;
    }
    internal void Save(ScheduleState state)
    {
        var json=JsonSerializer.Serialize(state);
        if(json.Length>10_000_000)throw new InvalidDataException("Cache palinsesto troppo grande.");
        using var tx=_db.BeginTransaction();
        using var cmd=_db.CreateCommand();cmd.Transaction=tx;
        cmd.CommandText="INSERT INTO schedule_v1(id,document) VALUES(1,$doc) ON CONFLICT(id) DO UPDATE SET document=excluded.document";
        cmd.Parameters.AddWithValue("$doc",json);
        cmd.ExecuteNonQuery();tx.Commit();
    }
    public void Dispose()=>_db.Dispose();
}
