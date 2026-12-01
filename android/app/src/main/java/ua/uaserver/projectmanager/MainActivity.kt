package ua.uaserver.projectmanager

import android.app.Activity
import android.app.AlertDialog
import android.os.Bundle
import android.view.View
import android.widget.*
import androidx.work.*
import java.util.concurrent.TimeUnit

class MainActivity : Activity() {
    private lateinit var taskStore: TaskStore
    private lateinit var projectStore: ProjectStore
    private lateinit var list: LinearLayout
    private lateinit var status: TextView
    private lateinit var site: EditText
    private lateinit var username: EditText
    private lateinit var password: EditText
    private var showingProjects = true

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        taskStore = TaskStore(this)
        projectStore = ProjectStore(this)

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(20, 20, 20, 20)
        }
        root.addView(TextView(this).apply {
            text = "UA Project Manager"
            textSize = 24f
        })
        status = TextView(this).apply {
            text = "Офлайн-режим готовий. Проєкти та задачі зберігаються на телефоні."
            setPadding(0, 8, 0, 8)
        }
        root.addView(status)

        site = EditText(this).apply { hint = "Адреса сайту (https://...)" }
        username = EditText(this).apply { hint = "WordPress логін" }
        password = EditText(this).apply { hint = "Пароль застосунку WordPress"; inputType = 129 }
        val prefs = SecurePrefs.get(this)
        site.setText(prefs.getString("site", ""))
        username.setText(prefs.getString("user", ""))
        root.addView(site)
        root.addView(username)
        root.addView(password)

        root.addView(Button(this).apply {
            text = "Зберегти доступ і синхронізувати"
            setOnClickListener {
                val address = site.text.toString().trim().trimEnd('/')
                if (!address.startsWith("https://", ignoreCase = true)) {
                    status.text = "Потрібна HTTPS-адреса сайту."
                    return@setOnClickListener
                }
                if (username.text.toString().isBlank() || password.text.toString().isBlank()) {
                    status.text = "Вкажіть логін і пароль застосунку WordPress."
                    return@setOnClickListener
                }
                prefs.edit().putString("site", address.replaceFirst(Regex("^https://", RegexOption.IGNORE_CASE), "https://"))
                    .putString("user", username.text.toString().trim())
                    .putString("pass", password.text.toString()).apply()
                scheduleSync()
                status.text = "Доступ збережено. Синхронізацію заплановано."
            }
        })

        val tabs = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        tabs.addView(Button(this).apply {
            text = "Проєкти"
            setOnClickListener { showingProjects = true; refresh() }
        }, LinearLayout.LayoutParams(0, -2, 1f))
        tabs.addView(Button(this).apply {
            text = "Задачі"
            setOnClickListener { showingProjects = false; refresh() }
        }, LinearLayout.LayoutParams(0, -2, 1f))
        root.addView(tabs)

        root.addView(Button(this).apply {
            text = "＋ Додати проєкт"
            setOnClickListener { showProjectEditor(null) }
        })
        root.addView(Button(this).apply {
            text = "＋ Додати задачу"
            setOnClickListener { addTask() }
        })

        root.addView(Button(this).apply {
            text = "Синхронізувати зараз"
            setOnClickListener {
                scheduleSync()
                status.text = "Синхронізація очікує на доступ до інтернету…"
            }
        })

        val scroll = ScrollView(this)
        list = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        scroll.addView(list)
        root.addView(scroll, LinearLayout.LayoutParams(-1, 0, 1f))
        setContentView(root)

        refresh()
        scheduleSync()
    }

    private fun showProjectEditor(project: LocalProject?) {
        val name = EditText(this).apply { hint = "Назва проєкту"; setText(project?.name ?: "") }
        val description = EditText(this).apply {
            hint = "Опис проєкту"
            minLines = 3
            setText(project?.description ?: "")
        }
        val types = listOf("wordpress", "android", "windows", "web", "other")
        val type = Spinner(this).apply {
            adapter = ArrayAdapter(this@MainActivity, android.R.layout.simple_spinner_dropdown_item, types)
            setSelection(types.indexOf(project?.projectType ?: "wordpress").coerceAtLeast(0))
        }
        val statuses = listOf("active", "development", "paused", "archived")
        val projectStatus = Spinner(this).apply {
            adapter = ArrayAdapter(this@MainActivity, android.R.layout.simple_spinner_dropdown_item, statuses)
            setSelection(statuses.indexOf(project?.status ?: "active").coerceAtLeast(0))
        }
        val version = EditText(this).apply { hint = "Версія"; setText(project?.version ?: "1.0.0") }
        val website = EditText(this).apply {
            hint = "URL сайту (необов’язково)"
            setText(project?.websiteUrl ?: "")
        }
        val form = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(32, 12, 32, 4)
            addView(name)
            addView(description)
            addView(TextView(this@MainActivity).apply { text = "Тип проєкту" })
            addView(type)
            addView(TextView(this@MainActivity).apply { text = "Статус" })
            addView(projectStatus)
            addView(version)
            addView(website)
        }
        AlertDialog.Builder(this)
            .setTitle(if (project == null) "Новий проєкт" else "Редагувати проєкт")
            .setView(form)
            .setNegativeButton("Скасувати", null)
            .setPositiveButton("Зберегти") { _, _ ->
                val title = name.text.toString().trim()
                if (title.isEmpty()) {
                    status.text = "Вкажіть назву проєкту."
                    return@setPositiveButton
                }
                if (project == null) {
                    projectStore.add(
                        title, description.text.toString(), type.selectedItem.toString(),
                        projectStatus.selectedItem.toString(), version.text.toString().ifBlank { "1.0.0" },
                        website.text.toString().trim()
                    )
                } else {
                    projectStore.update(
                        project.uuid, title, description.text.toString(), type.selectedItem.toString(),
                        projectStatus.selectedItem.toString(), version.text.toString().ifBlank { "1.0.0" },
                        website.text.toString().trim()
                    )
                }
                showingProjects = true
                refresh()
                scheduleSync()
            }.show()
    }

    private fun addTask() {
        val title = EditText(this).apply { hint = "Назва задачі" }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3 }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2 }
        val executor = Spinner(this)
        executor.adapter = ArrayAdapter(this, android.R.layout.simple_spinner_dropdown_item,
            listOf("Google AI", "ChatGPT", "AI Studio", "DeepSeek", "GitHub Copilot", "Власний виконавець"))
        val box = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(24, 12, 24, 12)
            addView(title); addView(description); addView(notes); addView(executor)
        }
        AlertDialog.Builder(this).setTitle("Нова задача").setView(box)
            .setNegativeButton("Скасувати", null)
            .setPositiveButton("Зберегти") { _, _ ->
                val taskTitle = title.text.toString().trim()
                if (taskTitle.isNotEmpty()) {
                    taskStore.add(taskTitle, description.text.toString(), notes.text.toString(), executor.selectedItem.toString())
                    showingProjects = false
                    refresh()
                    scheduleSync()
                }
            }.show()
    }

    private fun editTask(task: LocalTask) {
        val title = EditText(this).apply { hint = "Назва задачі"; setText(task.title) }
        val description = EditText(this).apply { hint = "Опис задачі"; minLines = 3; setText(task.description) }
        val notes = EditText(this).apply { hint = "Власні нотатки"; minLines = 2; setText(task.notes) }
        val executor = EditText(this).apply { hint = "Виконавець"; setText(task.executor) }
        val box = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(24, 12, 24, 12)
            addView(title); addView(description); addView(notes); addView(executor)
        }
        AlertDialog.Builder(this).setTitle("Редагувати задачу").setView(box)
            .setNegativeButton("Скасувати", null)
            .setPositiveButton("Зберегти") { _, _ ->
                val taskTitle = title.text.toString().trim()
                if (taskTitle.isNotEmpty()) {
                    taskStore.update(task.uuid, taskTitle, description.text.toString(), notes.text.toString(), executor.text.toString())
                    refresh()
                    scheduleSync()
                }
            }.show()
    }

    private fun refresh() {
        list.removeAllViews()
        if (showingProjects) {
            val projects = projectStore.all()
            if (projects.isEmpty()) {
                list.addView(TextView(this).apply {
                    text = "Проєктів поки немає. Натисніть «Додати проєкт». Проєкти, створені офлайн, автоматично відправляться на сайт після появи інтернету."
                    setPadding(8, 24, 8, 24)
                })
            }
            for (project in projects) {
                val card = LinearLayout(this).apply {
                    orientation = LinearLayout.VERTICAL
                    setPadding(12, 14, 12, 14)
                }
                card.addView(TextView(this).apply { text = project.name; textSize = 19f })
                card.addView(TextView(this).apply {
                    text = "${project.projectType} · ${project.status} · v${project.version}"
                })
                if (project.description.isNotBlank()) card.addView(TextView(this).apply { text = project.description })
                if (project.websiteUrl.isNotBlank()) card.addView(TextView(this).apply { text = project.websiteUrl })
                card.addView(TextView(this).apply {
                    text = if (project.pending) "Очікує синхронізації" else "Синхронізовано з WordPress"
                    textSize = 12f
                })
                card.addView(Button(this).apply {
                    text = "Редагувати"
                    setOnClickListener { showProjectEditor(project) }
                })
                list.addView(card)
                list.addView(View(this).apply { setBackgroundColor(0xFFDDDDDD.toInt()) },
                    LinearLayout.LayoutParams(-1, 1))
            }
        } else {
            val tasks = taskStore.all()
            for (task in tasks) {
                val card = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(8, 12, 8, 12) }
                card.addView(TextView(this).apply { text = task.title; textSize = 18f })
                if (task.executor.isNotBlank()) card.addView(TextView(this).apply { text = "Виконавець: " + task.executor })
                if (task.description.isNotBlank()) card.addView(TextView(this).apply { text = task.description })
                if (task.notes.isNotBlank()) card.addView(TextView(this).apply { text = "Нотатки: " + task.notes })
                card.addView(CheckBox(this).apply {
                    text = "Виконано"
                    isChecked = task.status == "completed"
                    setOnCheckedChangeListener { _, checked ->
                        taskStore.setStatus(task.uuid, if (checked) "completed" else "pending")
                        refresh()
                        scheduleSync()
                    }
                })
                card.addView(Button(this).apply { text = "Редагувати"; setOnClickListener { editTask(task) } })
                card.addView(TextView(this).apply {
                    text = if (task.pending) "Очікує синхронізації" else "Синхронізовано"
                    textSize = 12f
                })
                list.addView(card)
                list.addView(View(this).apply { setBackgroundColor(0xFFDDDDDD.toInt()) },
                    LinearLayout.LayoutParams(-1, 1))
            }
        }
    }

    private fun scheduleSync() {
        val request = OneTimeWorkRequestBuilder<SyncWorker>().setConstraints(
            Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
        ).setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS).build()
        WorkManager.getInstance(this).enqueueUniqueWork("uapm-mobile-sync", ExistingWorkPolicy.KEEP, request)
        val periodic = PeriodicWorkRequestBuilder<SyncWorker>(15, TimeUnit.MINUTES)
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build()
        WorkManager.getInstance(this).enqueueUniquePeriodicWork("uapm-mobile-periodic", ExistingPeriodicWorkPolicy.KEEP, periodic)
    }
}
