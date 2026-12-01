package ua.uaserver.projectmanager

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

data class LocalProject(
    val uuid: String,
    val serverId: Int,
    val name: String,
    val description: String,
    val projectType: String,
    val status: String,
    val version: String,
    val websiteUrl: String,
    val pending: Boolean
)

class ProjectStore(context: Context) : SQLiteOpenHelper(context, "uapm_projects.db", null, 1) {
    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("""CREATE TABLE projects(
            local_uuid TEXT PRIMARY KEY,
            server_id INTEGER NOT NULL DEFAULT 0,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            project_type TEXT NOT NULL DEFAULT 'wordpress',
            status TEXT NOT NULL DEFAULT 'active',
            version TEXT NOT NULL DEFAULT '1.0.0',
            website_url TEXT NOT NULL DEFAULT '',
            pending INTEGER NOT NULL DEFAULT 1
        )""")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {}

    fun all(): List<LocalProject> {
        val result = mutableListOf<LocalProject>()
        readableDatabase.rawQuery("SELECT * FROM projects ORDER BY name COLLATE NOCASE", null).use { c ->
            while (c.moveToNext()) {
                result += LocalProject(
                    c.getString(0), c.getInt(1), c.getString(2), c.getString(3),
                    c.getString(4), c.getString(5), c.getString(6), c.getString(7), c.getInt(8) == 1
                )
            }
        }
        return result
    }

    fun add(name: String, description: String, type: String, status: String, version: String, websiteUrl: String): String {
        val uuid = UUID.randomUUID().toString()
        val values = ContentValues().apply {
            put("local_uuid", uuid)
            put("server_id", 0)
            put("name", name)
            put("description", description)
            put("project_type", type)
            put("status", status)
            put("version", version)
            put("website_url", websiteUrl)
            put("pending", 1)
        }
        writableDatabase.insertOrThrow("projects", null, values)
        return uuid
    }

    fun update(uuid: String, name: String, description: String, type: String, status: String, version: String, websiteUrl: String) {
        val values = ContentValues().apply {
            put("name", name)
            put("description", description)
            put("project_type", type)
            put("status", status)
            put("version", version)
            put("website_url", websiteUrl)
            put("pending", 1)
        }
        writableDatabase.update("projects", values, "local_uuid=?", arrayOf(uuid))
    }

    fun pending(): JSONArray {
        val result = JSONArray()
        readableDatabase.rawQuery("SELECT * FROM projects WHERE pending=1", null).use { c ->
            while (c.moveToNext()) {
                result.put(JSONObject()
                    .put("client_uuid", c.getString(0))
                    .put("server_id", c.getInt(1))
                    .put("name", c.getString(2))
                    .put("description", c.getString(3))
                    .put("project_type", c.getString(4))
                    .put("status", c.getString(5))
                    .put("version", c.getString(6))
                    .put("website_url", c.getString(7)))
            }
        }
        return result
    }

    fun markSynced(uuid: String, serverId: Int) {
        val values = ContentValues().apply {
            put("server_id", serverId)
            put("pending", 0)
        }
        writableDatabase.update("projects", values, "local_uuid=?", arrayOf(uuid))
    }

    fun mergeServer(project: JSONObject) {
        val id = project.optInt("id", 0)
        if (id <= 0) return
        var existingUuid: String? = null
        val localPending = readableDatabase.rawQuery(
            "SELECT local_uuid, pending FROM projects WHERE server_id=? LIMIT 1", arrayOf(id.toString())
        ).use {
            if (it.moveToFirst()) {
                existingUuid = it.getString(0)
                it.getInt(1) == 1
            } else false
        }
        if (localPending) return

        val uuid = existingUuid ?: "server-$id"
        val values = ContentValues().apply {
            put("local_uuid", uuid)
            put("server_id", id)
            put("name", project.optString("name"))
            put("description", project.optString("description"))
            put("project_type", project.optString("project_type", "wordpress"))
            put("status", project.optString("status", "active"))
            put("version", project.optString("version", "1.0.0"))
            put("website_url", project.optString("website_url"))
            put("pending", 0)
        }
        writableDatabase.insertWithOnConflict("projects", null, values, SQLiteDatabase.CONFLICT_REPLACE)
    }
}
